<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Str;

class BankMutationParserService
{
    /**
     * Map of Indonesian month names to English month names for Carbon parsing.
     */
    protected array $monthTranslations = [
        'januari'   => 'January',
        'februari'  => 'February',
        'maret'     => 'March',
        'april'     => 'April',
        'mei'       => 'May',
        'juni'      => 'June',
        'juli'      => 'July',
        'agustus'   => 'August',
        'september' => 'September',
        'oktober'   => 'October',
        'november'  => 'November',
        'desember'  => 'December',
        'jan'       => 'Jan',
        'feb'       => 'Feb',
        'mar'       => 'Mar',
        'apr'       => 'Apr',
        'mei'       => 'May',
        'jun'       => 'Jun',
        'jul'       => 'Jul',
        'agu'       => 'Aug',
        'sep'       => 'Sep',
        'okt'       => 'Oct',
        'nov'       => 'Nov',
        'des'       => 'Dec',
    ];

    /**
     * Baris yang ditolak pada parse() terakhir. Jika tidak kosong, file tidak boleh diimpor.
     */
    protected array $errors = [];

    /** Baris Jenius yang nominalnya diperbaiki otomatis, untuk dicek ulang Finance. */
    protected array $notices = [];

    /**
     * Rupiah bulat berpemisah ribuan tanpa desimal: "11,735,000" atau "5.000" (format asli
     * Jenius). Parser umum membaca angka ini sebagai desimal ("11,735,000" menjadi 11,735),
     * jadi file seperti ini ditolak kecuali format Jenius dipilih.
     */
    protected const COMMA_THOUSANDS_PATTERN = '/^\d{1,3}(,\d{3})+$/';

    protected const DOT_THOUSANDS_PATTERN = '/^\d{1,3}(\.\d{3})+$/';

    /**
     * Mutasi Jenius di bawah nilai ini hampir pasti angka yang nolnya hilang di Excel
     * ("5.000" dibaca Excel sebagai 5), jadi dikali 1.000.
     */
    protected const JENIUS_MIN_AMOUNT = 1000;

    /**
     * Toleransi pembulatan saat mencocokkan saldo berjalan Jenius.
     */
    protected const SALDO_TOLERANCE = 0.5;

    public function errors(): array
    {
        return $this->errors;
    }

    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * Parse a CSV bank mutation file with auto-header detection and flexible format handling.
     *
     * @param string $filePath Absolute path to the uploaded CSV file
     * @param string $forcedBankSource 'AUTO'|'BCA'|'MANDIRI'|'JENIUS'
     * @return array List of parsed mutation records
     */
    public function parse(string $filePath, string $forcedBankSource = 'AUTO'): array
    {
        $this->errors = [];
        $this->notices = [];
        $forcedBankSource = strtoupper($forcedBankSource);

        if (!file_exists($filePath)) {
            return [];
        }

        // 1. Read file and remove UTF-8 BOM
        $content = file_get_contents($filePath);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        // Normalize line endings
        $content = str_replace("\r\n", "\n", $content);
        $content = str_replace("\r", "\n", $content);
        file_put_contents($filePath, $content);

        // 2. Detect delimiter
        $handle = fopen($filePath, 'r');
        $sampleLines = [];
        for ($i = 0; $i < 10 && !feof($handle); $i++) {
            $sampleLines[] = fgets($handle);
        }
        fclose($handle);
        $delimiter = $this->detectDelimiter($sampleLines);

        // 3. Parse CSV rows properly handling multiline quotes
        $allRows = [];
        $handle = fopen($filePath, 'r');
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $allRows[] = $row;
        }
        fclose($handle);

        if (empty($allRows)) {
            return [];
        }

        // 4. Find header row index and column map
        $headerInfo = $this->findHeaderRow($allRows);
        
        // Fallback for headerless data (e.g. user copied data without headers)
        if (!$headerInfo && isset($allRows[0]) && is_array($allRows[0]) && count($allRows[0]) >= 4) {
            $firstCol = trim((string)$allRows[0][0]);
            // If the first column looks like a date or 'PEND'
            if (preg_match('/^\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}/', $firstCol) || strtoupper($firstCol) === 'PEND') {
                $headerInfo = [
                    'index' => -1, // Start processing from row 0 (since index + 1 = 0)
                    'map' => [
                        'date'   => 0,
                        'desc'   => 1,
                        'jumlah' => 3,
                        'kredit' => null,
                        'debit'  => null,
                    ]
                ];
            }
        }

        if (!$headerInfo) {
            return [];
        }

        $headerRowIndex = $headerInfo['index'];
        $colMap         = $headerInfo['map'];
        $parsedRecords  = [];

        // Cek saldo berjalan (khusus Jenius): saldo terakhir yang tertulis dan
        // perubahan bersih sejak baris itu.
        $lastSaldo    = null;
        $lastSaldoRow = null;
        $netSinceSaldo = 0.0;

        // 5. Process data rows after header
        for ($i = $headerRowIndex + 1; $i < count($allRows); $i++) {
            $row = $allRows[$i];

            // Skip completely empty rows
            if (!is_array($row) || empty(array_filter($row))) {
                continue;
            }

            // Extract raw fields using column map
            $dateRaw  = isset($colMap['date']) && isset($row[$colMap['date']]) ? trim($row[$colMap['date']]) : null;
            $descRaw  = isset($colMap['desc']) && isset($row[$colMap['desc']]) ? trim($row[$colMap['desc']]) : '';

            if (!$dateRaw) {
                continue;
            }

            // Parse date
            $dateParsed = $this->parseDate($dateRaw);
            if (!$dateParsed) {
                continue; // Skip invalid date rows (e.g. footers/totals)
            }

            // Extract amounts and determine mutation type
            if ($forcedBankSource === 'JENIUS') {
                // "02-Nov" (tahun hilang karena Excel) dibaca dengan tahun berjalan oleh parseDate().
                $amountInfo = $this->parseJeniusAmount($row, $colMap, $i + 1, $dateRaw, $descRaw);
                if (!$amountInfo) {
                    $lastSaldo = null; // Rantai saldo tidak bisa dicek melewati baris yang ditolak.
                    continue;
                }

                $netSinceSaldo += $amountInfo['type'] === 'IN' ? $amountInfo['amount'] : -$amountInfo['amount'];

                $saldo = $this->parseJeniusSaldo($row, $colMap, $i + 1, $dateRaw, $descRaw);
                if ($saldo === false) {
                    $lastSaldo = null;
                } elseif ($saldo !== null) {
                    if ($lastSaldo !== null) {
                        $expected = $lastSaldo + $netSinceSaldo;
                        if (abs($expected - $saldo) > self::SALDO_TOLERANCE) {
                            $this->errors[] = $this->rowLabel($i + 1, $dateRaw, $descRaw)
                                . ': saldo tertulis ' . $this->rupiah($saldo) . ', tetapi hasil hitung dari baris '
                                . $lastSaldoRow . ' adalah ' . $this->rupiah($expected)
                                . ' (selisih ' . $this->rupiah(abs($expected - $saldo)) . '). Periksa nominal di antara kedua baris itu.';
                        }
                    }
                    $lastSaldo     = $saldo;
                    $lastSaldoRow  = $i + 1;
                    $netSinceSaldo = 0.0;
                }
            } else {
                $rejection = $this->detectCommaThousandsAmount($row, $colMap);
                if ($rejection !== null) {
                    $this->errors[] = $this->rowLabel($i + 1, $dateRaw, $descRaw)
                        . ": nominal {$rejection} tidak berdesimal (format Jenius). Pilih format bank \"Jenius\" jika ini file Jenius.";
                    continue;
                }
                $amountInfo = $this->parseAmountAndType($row, $colMap);
            }
            if (!$amountInfo || $amountInfo['amount'] <= 0) {
                continue;
            }

            // Determine bank source
            $bankSource = $forcedBankSource !== 'AUTO'
                ? $forcedBankSource
                : ($amountInfo['format'] === 'COMBINED' ? 'BCA' : 'MANDIRI');

            $parsedRecords[] = [
                'date'          => $dateParsed,
                'description'   => $descRaw ?: 'Mutasi Bank',
                'amount'        => $amountInfo['amount'],
                'mutation_type' => $amountInfo['type'],
                'bank_source'   => $bankSource,
            ];
        }

        return $parsedRecords;
    }

    /**
     * Baca nominal Jenius: Kredit = uang masuk, Debit = uang keluar, rupiah bulat.
     * Diterima "5.000" (format asli Jenius), "5,000" dan "5000". Nominal yang tidak
     * sesuai format atau di bawah Rp 1.000 (mis. "929.78" atau "5" karena nol hilang
     * di Excel) dicatat sebagai error, bukan ditebak.
     */
    protected function parseJeniusAmount(array $row, array $colMap, int $rowNumber, string $dateRaw, string $descRaw): ?array
    {
        if (!isset($colMap['kredit']) && !isset($colMap['debit'])) {
            $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw) . ': kolom Debit/Kredit tidak ditemukan.';

            return null;
        }

        $values = [];
        foreach (['kredit' => 'IN', 'debit' => 'OUT'] as $column => $type) {
            $raw = $this->jeniusCell($row, $colMap, $column);
            if ($raw === '' || $raw === '-' || $raw === '0') {
                continue;
            }
            $amount = $this->jeniusNumber($raw);
            if ($amount === null) {
                $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw)
                    . ": nominal \"{$raw}\" tidak sesuai format Jenius (contoh benar: 929.780). Kemungkinan angka nol hilang di Excel.";

                return null;
            }
            if ($amount < self::JENIUS_MIN_AMOUNT) {
                $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw)
                    . ": nominal \"{$raw}\" di bawah Rp 1.000. Kemungkinan angka nol hilang di Excel (mis. 5.000 menjadi 5).";

                return null;
            }
            if ($this->excelLostZeros($raw)) {
                $this->notices[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw) . ": {$raw} dibaca " . $this->rupiah($amount);
            }
            $values[$type] = $amount;
        }

        if (count($values) > 1) {
            $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw) . ': kolom Debit dan Kredit sama-sama terisi.';

            return null;
        }

        foreach ($values as $type => $amount) {
            return ['amount' => $amount, 'type' => $type, 'format' => 'SEPARATE'];
        }

        return null;
    }

    /**
     * Saldo Jenius pada baris ini: angka, null jika kosong, atau false jika formatnya rusak.
     */
    protected function parseJeniusSaldo(array $row, array $colMap, int $rowNumber, string $dateRaw, string $descRaw): float|false|null
    {
        $raw = $this->jeniusCell($row, $colMap, 'saldo');
        if ($raw === '' || $raw === '-') {
            return null;
        }

        $saldo = $this->jeniusNumber($raw);
        if ($saldo === null) {
            $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw)
                . ": saldo \"{$raw}\" tidak sesuai format Jenius (contoh benar: 21.165.420). Kemungkinan angka nol hilang di Excel.";

            return false;
        }

        return $saldo;
    }

    protected function jeniusCell(array $row, array $colMap, string $column): string
    {
        $raw = isset($colMap[$column], $row[$colMap[$column]]) ? trim((string) $row[$colMap[$column]]) : '';

        return trim(preg_replace('/^(rp\.?|idr)\s*/i', '', $raw));
    }

    /**
     * Rupiah bulat dari "5.000", "5,000" atau "5000"; null untuk bentuk lain (mis. "929.78").
     */
    protected function jeniusNumber(string $raw): ?float
    {
        if ($this->excelLostZeros($raw)) {
            return $this->restoreLostZeros($raw);
        }
        if (preg_match(self::DOT_THOUSANDS_PATTERN, $raw)) {
            return (float) str_replace('.', '', $raw);
        }
        if (preg_match(self::COMMA_THOUSANDS_PATTERN, $raw)) {
            return (float) str_replace(',', '', $raw);
        }
        if (preg_match('/^\d+$/', $raw)) {
            return (float) $raw;
        }

        return null;
    }

    /**
     * Nominal Jenius yang nol belakangnya hilang di Excel: "5.000" menjadi 5, "929.780" menjadi
     * 929.78, "11.735.300" menjadi 11.735.3. Mutasi Jenius di bawah Rp 1.000 tidak ada.
     */
    protected function excelLostZeros(string $raw): bool
    {
        return (bool) preg_match('/^\d+(\.\d{3})*\.\d{1,2}$/', $raw)
            || (ctype_digit($raw) && (float) $raw < self::JENIUS_MIN_AMOUNT);
    }

    /**
     * Kembalikan nol yang hilang: kelompok terakhir dilengkapi jadi 3 digit, angka bulat dikali 1.000.
     */
    protected function restoreLostZeros(string $raw): float
    {
        if (! str_contains($raw, '.')) {
            return (float) $raw * 1000;
        }

        $last = strrpos($raw, '.');

        return (float) (str_replace('.', '', substr($raw, 0, $last)) . str_pad(substr($raw, $last + 1), 3, '0'));
    }

    protected function rupiah(float $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    /**
     * Nominal Debit/Kredit berpemisah ribuan tanpa desimal ("11,735,000" atau "5.000"), atau null.
     */
    protected function detectCommaThousandsAmount(array $row, array $colMap): ?string
    {
        foreach (['kredit', 'debit'] as $column) {
            $raw = isset($colMap[$column], $row[$colMap[$column]]) ? trim((string) $row[$colMap[$column]]) : '';
            if (preg_match(self::COMMA_THOUSANDS_PATTERN, $raw) || preg_match(self::DOT_THOUSANDS_PATTERN, $raw)) {
                return $raw;
            }
        }

        return null;
    }

    protected function rowLabel(int $rowNumber, string $dateRaw, string $descRaw): string
    {
        return "Baris {$rowNumber} ({$dateRaw}, " . Str::limit($descRaw ?: '-', 40) . ')';
    }

    /**
     * Detect CSV delimiter from sample lines.
     */
    protected function detectDelimiter(array $lines): string
    {
        $sample = implode("\n", array_slice($lines, 0, 10));
        $semicolonCount = substr_count($sample, ';');
        $commaCount     = substr_count($sample, ',');
        $tabCount       = substr_count($sample, "\t");

        if ($semicolonCount > $commaCount && $semicolonCount > $tabCount) {
            return ';';
        }
        if ($tabCount > $commaCount && $tabCount > $semicolonCount) {
            return "\t";
        }
        return ',';
    }

    /**
     * Scan rows to find the row containing header keywords.
     */
    protected function findHeaderRow(array $rows): ?array
    {
        foreach ($rows as $index => $row) {
            if (!is_array($row)) continue;
            
            $normalizedRow = array_map(fn ($item) => strtolower(trim((string)$item)), $row);

            $dateCol   = null;
            $descCol   = null;
            $jumlahCol = null;
            $kreditCol = null;
            $debitCol  = null;
            $saldoCol  = null;

            foreach ($normalizedRow as $colIdx => $val) {
                if (in_array($val, ['tgl', 'tanggal', 'date', 'trans date', 'posting date'])) {
                    $dateCol = $colIdx;
                } elseif (in_array($val, ['keterangan', 'deskripsi', 'description', 'uraian', 'remark'])) {
                    $descCol = $colIdx;
                } elseif (in_array($val, ['jumlah', 'amount', 'mutasi'])) {
                    $jumlahCol = $colIdx;
                } elseif (in_array($val, ['kredit', 'credit', 'cr'])) {
                    $kreditCol = $colIdx;
                } elseif (in_array($val, ['debit', 'db'])) {
                    $debitCol = $colIdx;
                } elseif (in_array($val, ['saldo', 'balance'])) {
                    $saldoCol = $colIdx;
                }
            }

            // Valid header if it has date AND (description OR amount/credit/debit)
            if ($dateCol !== null && ($descCol !== null || $jumlahCol !== null || $kreditCol !== null || $debitCol !== null)) {
                return [
                    'index' => $index,
                    'map'   => [
                        'date'   => $dateCol,
                        'desc'   => $descCol,
                        'jumlah' => $jumlahCol,
                        'kredit' => $kreditCol,
                        'debit'  => $debitCol,
                        'saldo'  => $saldoCol,
                    ],
                ];
            }
        }

        return null;
    }

    /**
     * Parse date string into Y-m-d format safely.
     */
    protected function parseDate(string $dateRaw): ?string
    {
        $dateRaw = trim($dateRaw);

        // 1. Handle BCA's "PEND" (Pending) status by defaulting to today's date
        if (strtoupper($dateRaw) === 'PEND' || str_starts_with(strtoupper($dateRaw), 'PEND')) {
            return Carbon::today()->format('Y-m-d');
        }

        // Ignore hashes like "############" or extremely short invalid strings
        if (str_contains($dateRaw, '#') || strlen($dateRaw) < 6) {
            return null;
        }

        // 2. Check for standard DD/MM/YY or DD/MM/YYYY format FIRST
        // (Because Carbon::parse automatically assumes MM/DD/YY when using slashes)
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})(?:\s+|$)/', $dateRaw, $matches)) {
            $day   = str_pad($matches[1], 2, '0', STR_PAD_LEFT);
            $month = str_pad($matches[2], 2, '0', STR_PAD_LEFT);
            $year  = strlen($matches[3]) === 2 ? '20' . $matches[3] : $matches[3];
            
            // Validate valid date (e.g., not 31 Feb)
            if (checkdate((int)$month, (int)$day, (int)$year)) {
                return "{$year}-{$month}-{$day}";
            }
        }

        // 2. Translate Indonesian month names to English
        $cleanStr = strtolower($dateRaw);
        foreach ($this->monthTranslations as $idMonth => $enMonth) {
            if (str_contains($cleanStr, $idMonth)) {
                $cleanStr = str_replace($idMonth, strtolower($enMonth), $cleanStr);
                break;
            }
        }

        // 3. Try standard Carbon parsing as fallback
        try {
            return Carbon::parse($cleanStr)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Extract amount and type (IN / OUT).
     */
    protected function parseAmountAndType(array $row, array $colMap): ?array
    {
        // 1. Separate Credit & Debit columns (Mandiri style statement)
        if (isset($colMap['kredit']) || isset($colMap['debit'])) {
            $kreditStr = isset($colMap['kredit']) && isset($row[$colMap['kredit']]) ? $row[$colMap['kredit']] : '0';
            $debitStr  = isset($colMap['debit']) && isset($row[$colMap['debit']])   ? $row[$colMap['debit']]  : '0';

            $kreditVal = $this->cleanNumber($kreditStr);
            $debitVal  = $this->cleanNumber($debitStr);

            // Pada rekening koran nasabah: 
            // Kolom Kredit = Uang Masuk (Bank menambah liabilitas ke nasabah)
            // Kolom Debit = Uang Keluar (Bank mengurangi liabilitas ke nasabah)
            if ($kreditVal > 0) {
                return ['amount' => $kreditVal, 'type' => 'IN', 'format' => 'SEPARATE'];
            } elseif ($debitVal > 0) {
                return ['amount' => $debitVal, 'type' => 'OUT', 'format' => 'SEPARATE'];
            }
        }

        // 2. Single Combined Amount column (BCA style)
        if (isset($colMap['jumlah']) && isset($row[$colMap['jumlah']])) {
            $jumlahStr = strtoupper($row[$colMap['jumlah']]);

            $isCredit = str_contains($jumlahStr, 'CR') || str_contains($jumlahStr, 'KREDIT');
            $amountVal = $this->cleanNumber($jumlahStr);

            if ($amountVal > 0) {
                return [
                    'amount' => $amountVal,
                    'type'   => $isCredit ? 'IN' : 'OUT',
                    'format' => 'COMBINED',
                ];
            }
        }

        return null;
    }

    /**
     * Clean numeric string: removes currency, commas, spaces, text.
     */
    protected function cleanNumber(string $val): float
    {
        // Remove currency symbols, CR, DB, spaces
        $clean = preg_replace('/[^\d\.\,]/i', '', $val);

        // If string contains both comma and dot (e.g., 1,234.56 or 1.234,56)
        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            if (strrpos($clean, '.') > strrpos($clean, ',')) {
                // Format: 1,234.56
                $clean = str_replace(',', '', $clean);
            } else {
                // Format: 1.234,56
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            }
        } else {
            // Replace comma with dot if comma is used as decimal separator
            $clean = str_replace(',', '.', $clean);
        }

        return (float) $clean;
    }
}
