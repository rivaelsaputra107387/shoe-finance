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

    /**
     * Rupiah bulat dengan koma sebagai pemisah ribuan, mis. "11,735,000" atau "929780".
     * Mutasi Jenius tidak pernah memakai desimal.
     */
    protected const JENIUS_AMOUNT_PATTERN = '/^\d{1,3}(,\d{3})+$|^\d+$/';

    /**
     * Angka berpemisah koma tanpa desimal (gaya Jenius). Parser umum membaca angka ini
     * sebagai desimal ("11,735,000" menjadi 11,735), jadi file seperti ini ditolak
     * kecuali format Jenius dipilih.
     */
    protected const COMMA_THOUSANDS_PATTERN = '/^\d{1,3}(,\d{3})+$/';

    public function errors(): array
    {
        return $this->errors;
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
                $amountInfo = $this->parseJeniusAmount($row, $colMap, $i + 1, $dateRaw, $descRaw);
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
     * Nominal yang tidak sesuai format (mis. "929.78" karena nol hilang saat
     * copy-paste) dicatat sebagai error, bukan ditebak.
     */
    protected function parseJeniusAmount(array $row, array $colMap, int $rowNumber, string $dateRaw, string $descRaw): ?array
    {
        if (!isset($colMap['kredit']) && !isset($colMap['debit'])) {
            $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw) . ': kolom Debit/Kredit tidak ditemukan.';

            return null;
        }

        $values = [];
        foreach (['kredit' => 'IN', 'debit' => 'OUT'] as $column => $type) {
            $raw = isset($colMap[$column], $row[$colMap[$column]]) ? trim((string) $row[$colMap[$column]]) : '';
            $raw = trim(preg_replace('/^(rp\.?|idr)\s*/i', '', $raw));
            if ($raw === '' || $raw === '-' || $raw === '0') {
                continue;
            }
            if (!preg_match(self::JENIUS_AMOUNT_PATTERN, $raw)) {
                $this->errors[] = $this->rowLabel($rowNumber, $dateRaw, $descRaw)
                    . ": nominal \"{$raw}\" tidak sesuai format Jenius (contoh benar: 929,780). Periksa angka nol yang hilang.";

                return null;
            }
            $values[$type] = (float) str_replace(',', '', $raw);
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
     * Nominal Debit/Kredit yang berbentuk "11,735,000" (tanpa desimal), atau null.
     */
    protected function detectCommaThousandsAmount(array $row, array $colMap): ?string
    {
        foreach (['kredit', 'debit'] as $column) {
            $raw = isset($colMap[$column], $row[$colMap[$column]]) ? trim((string) $row[$colMap[$column]]) : '';
            if (preg_match(self::COMMA_THOUSANDS_PATTERN, $raw)) {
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
