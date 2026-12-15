<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\ShopCreditEntry;
use App\Models\User;
use App\Support\BusinessTime;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Turns a Tally "Customer Outstanding" workbook into the shop credit ledger.
 *
 * The statement is one block per party: a header row (`NAME [ALIAS]` with the
 * area and phone in C and F), a column header, one row per voucher carrying
 * its date, type, number, amount and the amount already paid against it, then
 * a `Total` row whose Balance is the party's outstanding amount. The preview
 * never writes anything — the administrator edits, deletes and assigns staff
 * first, and only the confirmed payload is saved.
 */
class TransactionImportService
{
    /**
     * Voucher types that raise what the customer owes.
     *
     * @var list<string>
     */
    private const DEBIT_TYPES = ['sale', 'opening'];

    /**
     * @return array<string, mixed>
     */
    public function parse(UploadedFile $file): array
    {
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['xlsx', 'xlsm', 'xls'], true)) {
            throw new RuntimeException('Choose an Excel file (.xlsx).');
        }

        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (\Throwable $e) {
            throw new RuntimeException('That file could not be opened as a spreadsheet.', 0, $e);
        }

        $sheet = $spreadsheet->getActiveSheet();
        $rows = $this->grid($sheet);
        $blocks = $this->blocks($rows);
        $spreadsheet->disconnectWorksheets();

        if ($blocks === []) {
            throw new RuntimeException(
                'No customer outstanding blocks were found. Export the statement from Tally as .xlsx and try again.'
            );
        }

        $knownShops = Shop::withTrashed()->get(['id', 'name', 'location_name', 'gst_number', 'deleted_at'])->keyBy('id');

        // One pass over what is already imported, so the preview can grey out
        // transactions a previous import already wrote.
        $alreadyThere = [];
        $existingEntries = ShopCreditEntry::query()
            ->where('source', ShopCreditEntry::SOURCE_IMPORT)
            ->get(['shop_id', 'type', 'amount_paise', 'entry_date', 'reference']);
        foreach ($existingEntries as $existing) {
            $alreadyThere[$this->entryKey(
                $existing->shop_id,
                $existing->type,
                $existing->amount_paise,
                $existing->entry_date?->toDateString(),
                $existing->reference,
            )] = true;
        }

        $payload = [];
        foreach ($blocks as $block) {
            $payload[] = $this->formatBlock($block, $knownShops, $alreadyThere);
        }

        return [
            'rows' => $payload,
            'statement_date' => $this->statementDate($rows),
            'summary' => [
                'shops' => count($payload),
                'new_shops' => count(array_filter($payload, fn (array $row): bool => $row['shop']['is_new'])),
                'entries' => array_sum(array_map(fn (array $row): int => count($row['entries']), $payload)),
                'balance_paise' => array_sum(array_map(fn (array $row): int => $row['shop']['balance_paise'], $payload)),
            ],
        ];
    }

    /**
     * Saves the confirmed preview: creates new shops, applies the staff and
     * visibility decisions, then inserts new transactions and refreshes
     * billing details on matching imports.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function commit(array $payload, User $actor, bool $billingOnly = false): array
    {
        $rows = $payload['rows'] ?? [];
        if (! is_array($rows) || $rows === []) {
            throw new RuntimeException('There is nothing to import.');
        }

        $statementDate = $payload['statement_date'] ?? BusinessTime::today();

        return DB::transaction(fn (): array => $this->commitRows($rows, $actor, $statementDate, $billingOnly), 3);
    }

    private function commitRows(array $rows, User $actor, string $statementDate, bool $billingOnly): array
    {
        // Resolve against the current directory and serialize competing imports.
        $knownShops = Shop::withTrashed()->orderBy('id')->lockForUpdate()
            ->get(['id', 'name', 'location_name', 'gst_number', 'credit_last_transaction_details', 'is_visible_to_field', 'deleted_at'])->keyBy('id');
        $createdShops = 0;
        $createdEntries = 0;
        $updatedEntries = 0;
        $updatedShopDetails = 0;
        $skippedEntries = 0;
        $assignedShops = 0;
        $unmatchedShops = 0;
        $unmatchedEntries = 0;

        foreach ($rows as $row) {
            if (! is_array($row) || ($row['deleted'] ?? false) === true) {
                continue;
            }

            $shopData = is_array($row['shop'] ?? null) ? $row['shop'] : [];
            $shop = $this->resolveShop($shopData, $actor, $knownShops, $createdShops, $billingOnly);

            if ($shop === null) {
                if ($billingOnly) {
                    $unmatchedShops++;

                    continue;
                }

                throw new RuntimeException('A row is missing its shop name.');
            }

            if (! $billingOnly && array_key_exists('employee_ids', $row) && is_array($row['employee_ids'])) {
                $shop->staff()->sync(
                    collect($row['employee_ids'])->map(fn ($id): int => (int) $id)->unique()->values()->all()
                );
                $assignedShops++;
            }

            $shopChanges = $billingOnly ? [] : Arr::only($row, ['is_visible_to_field']) + array_filter(
                Arr::only($shopData, ['is_visible_to_field']),
                fn ($value): bool => $value !== null,
            );
            if (filled($shopData['last_transaction_details'] ?? null)) {
                $shopChanges['credit_last_transaction_details'] = $shopData['last_transaction_details'];
            }
            if ($shop->fill($shopChanges)->isDirty()) {
                if ($shop->isDirty('credit_last_transaction_details')) {
                    $updatedShopDetails++;
                }
                $shop->save();
            }

            foreach (($row['entries'] ?? []) as $entry) {
                if (! is_array($entry) || ($entry['deleted'] ?? false) === true) {
                    continue;
                }

                $amount = (int) ($entry['amount_paise'] ?? 0);
                if ($amount === 0) {
                    continue;
                }

                $type = (string) ($entry['type'] ?? ShopCreditEntry::TYPE_SALE);
                if (! array_key_exists($type, ShopCreditEntry::typeLabels())) {
                    $type = ShopCreditEntry::TYPE_ADJUSTMENT;
                }

                $reference = filled($entry['reference'] ?? null) ? (string) $entry['reference'] : null;
                $billing = array_filter(
                    Arr::only($entry, ShopCreditEntry::BILLING_FIELDS),
                    fn ($value): bool => filled($value),
                );
                if (isset($billing['delayed_days'])) {
                    $billing['delayed_days_as_of'] = $statementDate;
                }
                if ($billingOnly && $billing === []) {
                    continue;
                }

                $statementAdjustment = $this->isStatementAdjustment($type, $reference);
                $matching = ShopCreditEntry::query()
                    ->where('shop_id', $shop->id)
                    ->where('type', $type)
                    ->where('amount_paise', $amount)
                    ->where('reference', $reference)
                    ->when(! $statementAdjustment, fn ($query) => $query->where('entry_date', $entry['entry_date']))
                    ->when($statementAdjustment || $billingOnly, fn ($query) => $query->where('source', ShopCreditEntry::SOURCE_IMPORT))
                    ->orderByRaw('CASE WHEN source = ? THEN 0 ELSE 1 END', [ShopCreditEntry::SOURCE_IMPORT])
                    ->oldest('id')
                    ->first();

                if ($matching !== null) {
                    if ($matching->source === ShopCreditEntry::SOURCE_IMPORT && $matching->fill($billing)->isDirty()) {
                        $matching->saveQuietly();
                        $updatedEntries++;
                    } else {
                        $skippedEntries++;
                    }

                    continue;
                }

                if ($billingOnly) {
                    $unmatchedEntries++;

                    continue;
                }

                ShopCreditEntry::create([
                    'shop_id' => $shop->id,
                    'type' => $type,
                    'amount_paise' => $amount,
                    'entry_date' => (string) ($entry['entry_date'] ?? BusinessTime::today()),
                    'reference' => $reference,
                    'details' => filled($entry['details'] ?? null) ? (string) $entry['details'] : null,
                    ...$billing,
                    'source' => ShopCreditEntry::SOURCE_IMPORT,
                    'created_by' => $actor->id,
                ]);

                $createdEntries++;
            }
        }

        return [
            'shops_created' => $createdShops,
            'entries_created' => $createdEntries,
            'entries_updated' => $updatedEntries,
            'entries_skipped' => $skippedEntries,
            'shops_assigned' => $assignedShops,
            'shop_details_updated' => $updatedShopDetails,
            'shops_unmatched' => $unmatchedShops,
            'entries_unmatched' => $unmatchedEntries,
            'message' => $billingOnly ? sprintf(
                'Billing details updated on %d entries and %d shops. No match for %d shops and %d entries.',
                $updatedEntries,
                $updatedShopDetails,
                $unmatchedShops,
                $unmatchedEntries,
            ) : sprintf(
                '%d entries added, %d updated, %d unchanged. %d new shop%s, %d shop summaries updated.',
                $createdEntries,
                $updatedEntries,
                $skippedEntries,
                $createdShops,
                $createdShops === 1 ? '' : 's',
                $updatedShopDetails,
            ),
        ];
    }

    /**
     * The whole ledger as a workbook: one row per transaction, with the
     * running balance, plus a shop summary sheet.
     *
     * @param  list<Shop>  $shops
     * @return array{0: Spreadsheet, 1: string}
     */
    public function buildExport(iterable $shops): array
    {
        $spreadsheet = new Spreadsheet;
        $ledger = $spreadsheet->getActiveSheet();
        $ledger->setTitle('Transactions');

        $ledger->fromArray([[
            'Shop', 'Area', 'Type', 'Date', 'Reference', 'Details',
            'Debit (INR)', 'Credit (INR)', 'Outstanding (INR)', 'Source',
            'Invoice number', 'Billing date', 'Delayed days', 'Last transaction details',
        ]]);

        $summary = $spreadsheet->createSheet();
        $summary->setTitle('Outstanding');
        $summary->fromArray([['Shop', 'Area', 'Phone', 'Outstanding (INR)', 'Debits (INR)', 'Credits (INR)', 'Transactions', 'Last transaction details']]);

        $rowIndex = 2;
        foreach ($shops as $shop) {
            $entries = $shop->creditEntries;
            $balance = 0;
            $debits = 0;
            $credits = 0;

            foreach ($entries as $entry) {
                $balance += $entry->amount_paise;
                if ($entry->amount_paise > 0) {
                    $debits += $entry->amount_paise;
                } else {
                    $credits += $entry->amount_paise;
                }

                $ledger->setCellValue('A'.$rowIndex, $shop->name);
                $ledger->setCellValue('B'.$rowIndex, $shop->location_name);
                $ledger->setCellValue('C'.$rowIndex, ShopCreditEntry::typeLabels()[$entry->type] ?? $entry->type);
                $ledger->setCellValue('D'.$rowIndex, $entry->entry_date?->toDateString());
                $ledger->setCellValue('E'.$rowIndex, $entry->reference);
                $ledger->setCellValue('F'.$rowIndex, $entry->details);
                $ledger->setCellValue('G'.$rowIndex, $entry->amount_paise > 0 ? $entry->amount_paise / 100 : null);
                $ledger->setCellValue('H'.$rowIndex, $entry->amount_paise < 0 ? abs($entry->amount_paise) / 100 : null);
                $ledger->setCellValue('I'.$rowIndex, $balance / 100);
                $ledger->setCellValue('J'.$rowIndex, $entry->source);
                $ledger->setCellValueExplicit('K'.$rowIndex, $entry->invoice_number, DataType::TYPE_STRING);
                $ledger->setCellValue('L'.$rowIndex, $entry->billing_date?->toDateString());
                $ledger->setCellValue('M'.$rowIndex, $entry->currentDelayedDays());
                $ledger->setCellValueExplicit('N'.$rowIndex, $entry->last_transaction_details, DataType::TYPE_STRING);
                $rowIndex++;
            }

            // A shop with no history still appears in the summary.
            if ($entries->isEmpty()) {
                $ledger->setCellValue('A'.$rowIndex, $shop->name);
                $ledger->setCellValue('B'.$rowIndex, $shop->location_name);
                $ledger->setCellValue('J'.$rowIndex, 'no transactions');
                $rowIndex++;
            }

            $summary->setCellValue('A'.$rowIndex, $shop->name);
            $summary->setCellValue('B'.$rowIndex, $shop->location_name);
            $summary->setCellValue('C'.$rowIndex, $shop->phone);
            $summary->setCellValue('D'.$rowIndex, $balance / 100);
            $summary->setCellValue('E'.$rowIndex, $debits / 100);
            $summary->setCellValue('F'.$rowIndex, $credits / 100);
            $summary->setCellValue('G'.$rowIndex, $entries->count());
            $summary->setCellValueExplicit('H'.$rowIndex, $shop->credit_last_transaction_details, DataType::TYPE_STRING);
        }

        foreach ([[$ledger, 'N'], [$summary, 'H']] as [$sheet, $lastColumn]) {
            $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
            $sheet->freezePane('A2');
            foreach (range('A', $lastColumn) as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }
        }

        return [$spreadsheet, 'credit-ledger-'.BusinessTime::today().'.xlsx'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function blocks(array $rows): array
    {
        $blocks = [];
        $count = count($rows);
        $index = 1;

        while ($index <= $count) {
            $header = $rows[$index]['A'] ?? null;
            $next = $rows[$index + 1]['A'] ?? null;

            // A party header is the only row that both carries an alias in
            // brackets and is immediately followed by the column header.
            if (! is_string($header) || ! str_contains($header, '[') || $next !== 'VchDate') {
                $index++;

                continue;
            }

            $block = [
                'header' => $header,
                'area' => $this->text($rows[$index]['C'] ?? null),
                'phone_or_gstin' => $this->phoneOrGstin($rows[$index]['F'] ?? null),
                'vouchers' => [],
                'balance' => null,
                'paid' => null,
                'last_transaction_details' => null,
            ];

            $cursor = $index + 2;
            while ($cursor <= $count) {
                $first = $rows[$cursor]['A'] ?? null;

                if ($first === 'Total') {
                    $block['balance'] = $this->number($rows[$cursor]['I'] ?? null);
                    $block['paid'] = $this->number($rows[$cursor]['H'] ?? null);
                    $block['last_transaction_details'] = $this->lastTransaction($rows[$cursor]['K'] ?? null);
                    break;
                }

                // The next party starts without a Total of its own being
                // missed: stop so the outer loop reads it as a header.
                if (is_string($first) && str_contains($first, '[')) {
                    break;
                }

                if (is_numeric($first)) {
                    $block['vouchers'][] = $rows[$cursor];
                }

                $cursor++;
            }

            $blocks[] = $block;
            $index = max($cursor, $index + 1);
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Collection<int, Shop>  $knownShops
     * @param  array<string, true>  $alreadyThere
     * @return array<string, mixed>
     */
    private function formatBlock(array $block, $knownShops, array $alreadyThere): array
    {
        $name = $this->partyName($block['header']);
        $gstNumber = $this->gstinOrNull($block['phone_or_gstin']);
        $existing = $this->matchShop($knownShops, $name, $block['area'], $gstNumber);
        $shopId = $existing?->id;

        $entries = [];
        $balance = 0; // paise, so it compares directly with the printed total

        foreach ($block['vouchers'] as $voucher) {
            $date = $this->dateOf($voucher['A'] ?? null);
            $amount = $this->number($voucher['G'] ?? null);
            $paid = $this->number($voucher['H'] ?? null);
            $reference = $this->text($voucher['D'] ?? null) ?: null;
            $typeLabel = $this->text($voucher['C'] ?? null);
            $type = $this->typeOf($typeLabel);
            $isSale = $type === ShopCreditEntry::TYPE_SALE;
            $billing = [
                'invoice_number' => $isSale ? $reference : null,
                'billing_date' => $isSale ? $date : null,
            ];
            $delayedDays = filter_var($voucher['F'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => 99999],
            ]);

            if ($amount > 0) {
                $signed = in_array($type, self::DEBIT_TYPES, true) ? $amount : -$amount;
                $entryAmount = (int) round($signed * 100);
                $balance += $entryAmount;
                $entries[] = $this->entry(
                    $shopId,
                    $type,
                    $entryAmount,
                    $date,
                    $reference,
                    $typeLabel !== '' ? $typeLabel : null,
                    $alreadyThere,
                    [
                        ...$billing,
                        'delayed_days' => $delayedDays === false ? null : $delayedDays,
                        'last_transaction_details' => $this->lastTransaction($voucher['K'] ?? null),
                    ],
                );
            }

            // The statement books the money received against the same voucher
            // rather than listing receipts separately, so the paid column
            // becomes its own receipt row on the same day.
            if ($paid > 0 && in_array($type, self::DEBIT_TYPES, true)) {
                $receiptAmount = -(int) round($paid * 100);
                $balance += $receiptAmount;
                $entries[] = $this->entry(
                    $shopId,
                    ShopCreditEntry::TYPE_RECEIPT,
                    $receiptAmount,
                    $date,
                    $reference,
                    'Paid against '.$typeLabel.($reference !== null ? ' '.$reference : ''),
                    $alreadyThere,
                    $billing,
                );
            }
        }

        // A block with no printed total (the report ends mid-party) keeps
        // whatever its own transactions add up to.
        $declared = $block['balance'] === null
            ? $balance
            : (int) round(((float) $block['balance']) * 100);

        // Statements occasionally carry a party whose transactions do not
        // add up to the printed total (a return that only appears in the
        // "last transaction" column). One explicit adjustment keeps the
        // ledger equal to what the statement says is owed.
        if ($declared !== $balance) {
            $difference = $declared - $balance;
            $entries[] = $this->entry(
                $shopId,
                ShopCreditEntry::TYPE_ADJUSTMENT,
                $difference,
                BusinessTime::today(),
                'STATEMENT-ADJ',
                'Adjustment so the ledger matches the outstanding total printed on the statement',
                $alreadyThere,
            );
        }

        return [
            'shop' => [
                'existing_id' => $existing?->id,
                'name' => $name,
                'area' => $block['area'],
                'phone' => $this->phoneOrNull($block['phone_or_gstin']),
                'gst_number' => $gstNumber,
                'last_transaction_details' => $block['last_transaction_details'],
                'is_new' => $existing === null,
                'balance_paise' => $declared,
            ],
            'entries' => $entries,
            'balance_matches' => $declared === $balance,
        ];
    }

    /**
     * One ledger row for the preview, flagged when a previous import already
     * wrote exactly this transaction.
     *
     * @param  array<string, true>  $alreadyThere
     * @return array<string, mixed>
     */
    private function entry(
        ?int $shopId,
        string $type,
        int $amountPaise,
        string $date,
        ?string $reference,
        ?string $details,
        array $alreadyThere,
        array $billing = [],
    ): array {
        $key = $this->entryKey($shopId, $type, $amountPaise, $date, $reference);

        return [
            'type' => $type,
            'amount_paise' => $amountPaise,
            'entry_date' => $date,
            'reference' => $reference,
            'details' => $details,
            ...$billing,
            'already_imported' => isset($alreadyThere[$key]),
        ];
    }

    private function entryKey(?int $shopId, string $type, int $amountPaise, ?string $date, ?string $reference): string
    {
        if ($this->isStatementAdjustment($type, $reference)) {
            $date = null;
        }

        return implode('|', [$shopId ?? 0, $type, $amountPaise, $date ?? '', $reference ?? '']);
    }

    private function isStatementAdjustment(string $type, ?string $reference): bool
    {
        return $type === ShopCreditEntry::TYPE_ADJUSTMENT && $reference === 'STATEMENT-ADJ';
    }

    /**
     * @param  array<string, mixed>  $shopData
     */
    private function resolveShop(array $shopData, User $actor, Collection $knownShops, int &$createdShops, bool $existingOnly): ?Shop
    {
        $name = trim((string) ($shopData['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        if (! empty($shopData['existing_id'])) {
            return $knownShops->get((int) $shopData['existing_id']);
        }

        $match = $this->matchShop($knownShops, $name, $shopData['area'] ?? '', $shopData['gst_number'] ?? null);

        if ($match !== null || $existingOnly) {
            return $match;
        }

        $createdShops++;

        $shop = Shop::create([
            'created_by' => $actor->id,
            'name' => Str::limit($name, 120),
            'type' => Shop::TYPE_SHOP,
            'location_name' => Str::limit(trim((string) ($shopData['area'] ?? '')) ?: 'Not set', 120),
            'phone' => filled($shopData['phone'] ?? null) ? Str::limit((string) $shopData['phone'], 30) : null,
            'gst_number' => filled($shopData['gst_number'] ?? null) ? mb_strtoupper((string) $shopData['gst_number']) : null,
            'notes' => 'Imported from the Tally outstanding statement.',
            // Imported rows carry no pin: the executive drops the location
            // the next time they visit the shop.
            'latitude_e7' => 0,
            'longitude_e7' => 0,
            'is_visible_to_field' => (bool) ($shopData['is_visible_to_field'] ?? true),
        ]);
        $knownShops->put($shop->id, $shop);

        return $shop;
    }

    private function matchShop(Collection $knownShops, string $name, string $area, ?string $gstNumber): ?Shop
    {
        $key = $this->normaliseName($name);
        $matches = $knownShops->filter(fn (Shop $shop): bool => $this->normaliseName($shop->name) === $key);
        if ($matches->isEmpty() && filled($gstNumber)) {
            $matches = $knownShops->filter(fn (Shop $shop): bool => strcasecmp($shop->gst_number ?? '', $gstNumber) === 0);
        }
        if ($matches->count() <= 1) {
            return $matches->first();
        }

        $areaKey = $this->normaliseName($area);
        $areaMatches = $matches->filter(fn (Shop $shop): bool => $this->normaliseName($shop->location_name) === $areaKey);
        if ($areaMatches->count() === 1) {
            return $areaMatches->first();
        }

        $activeMatches = ($areaMatches->isNotEmpty() ? $areaMatches : $matches)
            ->reject(fn (Shop $shop): bool => $shop->trashed());
        if ($activeMatches->count() === 1) {
            return $activeMatches->first();
        }

        throw new RuntimeException('Multiple shops match "'.$name.'". Correct the matching shop names or areas in the directory before syncing.');
    }

    /**
     * Every cell of the sheet as a row-indexed grid of raw values.
     *
     * @param  Worksheet  $sheet
     * @return array<int, array<string, mixed>>
     */
    private function grid($sheet): array
    {
        $grid = [];
        $highest = (int) $sheet->getHighestRow();

        for ($row = 1; $row <= $highest; $row++) {
            $values = [];
            foreach (range('A', 'K') as $column) {
                $values[$column] = $sheet->getCell($column.$row)->getValue();
            }
            $grid[$row] = $values;
        }

        return $grid;
    }

    private function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');
    }

    private function lastTransaction(mixed $value): ?string
    {
        $text = $this->text($value);

        return $text === '' ? null : Str::limit($text, 2000, '');
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function statementDate(array $rows): ?string
    {
        foreach ($rows as $row) {
            $heading = $this->text($row['A'] ?? null);
            if ($heading === 'VchDate') {
                break;
            }
            if (preg_match('/\bas on\s+(\d{1,2}-[a-z]{3}-\d{4})$/i', $heading, $matches) === 1) {
                $date = DateTimeImmutable::createFromFormat('!j-M-Y', $matches[1]);

                return $date && strcasecmp($date->format('j-M-Y'), ltrim($matches[1], '0')) === 0
                    ? $date->format('Y-m-d')
                    : null;
            }
        }

        return null;
    }

    private function number(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $clean = str_replace([',', '₹'], '', trim($value));
            if (is_numeric($clean)) {
                return (float) $clean;
            }
        }

        return 0.0;
    }

    /**
     * `A T ASSOCIATES [A T ASSOCIATES]` → `A T ASSOCIATES`.
     */
    private function partyName(string $header): string
    {
        $before = strstr($header, '[', true);
        $name = trim($before !== false ? $before : $header);

        return $name !== '' ? $name : trim(preg_replace('/\[.*?\]/', '', $header) ?? $header);
    }

    private function normaliseName(string $name): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /**
     * `Phone : 9495146511` — but some exports put the GSTIN here instead.
     */
    private function phoneOrGstin(mixed $cell): string
    {
        $text = $this->text($cell);
        if ($text === '') {
            return '';
        }

        $value = str_contains($text, ':') ? trim(substr($text, (int) strpos($text, ':') + 1)) : $text;

        return $value;
    }

    private function phoneOrNull(string $value): ?string
    {
        if ($value === '' || $this->isGstin($value)) {
            return null;
        }

        return Str::limit(preg_replace('/\D+/', '', $value) ?: $value, 30);
    }

    private function gstinOrNull(string $value): ?string
    {
        return $this->isGstin($value) ? mb_strtoupper($value) : null;
    }

    private function isGstin(string $value): bool
    {
        return (bool) preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', strtoupper(trim($value)));
    }

    /**
     * Voucher types are free text in Tally exports; map them onto the six
     * ledger types the API accepts.
     */
    private function typeOf(string $label): string
    {
        $lower = mb_strtolower($label);

        return match (true) {
            str_contains($lower, 'opening') => ShopCreditEntry::TYPE_OPENING,
            str_contains($lower, 'return'), str_contains($lower, 'credit note') => ShopCreditEntry::TYPE_SALES_RETURN,
            str_contains($lower, 'receipt'), str_contains($lower, 'payment') => ShopCreditEntry::TYPE_RECEIPT,
            str_contains($lower, 'sale') => ShopCreditEntry::TYPE_SALE,
            default => ShopCreditEntry::TYPE_ADJUSTMENT,
        };
    }

    /**
     * Excel stores days since 1900-01-01 with the phantom 29 Feb 1900, which
     * the shared helper already accounts for.
     */
    private function dateOf(mixed $serial): string
    {
        if (is_numeric($serial)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $serial)->format('Y-m-d');
            } catch (\Throwable) {
                // Fall through to the text branch.
            }
        }

        if (is_string($serial)) {
            $parsed = strtotime($serial);
            if ($parsed !== false) {
                return date('Y-m-d', $parsed);
            }
        }

        return BusinessTime::today();
    }
}
