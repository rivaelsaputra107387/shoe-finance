<?php

namespace App\Http\Controllers;

use App\Models\BankMutation;
use App\Services\BankMutationParserService;
use App\Services\BankMutationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class BankMutationController extends Controller
{
    public function index(Request $request): Response
    {
        $query = BankMutation::with(['uploader', 'journalEntry'])
            ->whereNotIn('status', ['posted'])
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        if ($request->filled('bank_source')) {
            $query->where('bank_source', $request->bank_source);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('mutation_type')) {
            $query->where('mutation_type', $request->mutation_type);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where('description', 'like', "%{$search}%");
        }

        $mutations = $query->paginate(25)->withQueryString();

        return Inertia::render('Transactions/BankMutations', [
            'mutations' => $mutations,
            'filters'   => $request->only(['bank_source', 'status', 'mutation_type', 'date_preset', 'start_date', 'end_date', 'search']),
        ]);
    }

    public function archive(Request $request): Response
    {
        $query = $this->buildArchiveQuery($request);
        $mutations = $query->paginate(25)->withQueryString();

        return Inertia::render('Transactions/TransactionArchive', [
            'mutations' => $mutations,
            'filters'   => $request->only(['bank_source', 'mutation_type', 'date_preset', 'start_date', 'end_date', 'search']),
        ]);
    }

    public function exportArchivePdf(Request $request)
    {
        $query = $this->buildArchiveQuery($request);
        $mutations = $query->get();

        $totalIn = $mutations->where('mutation_type', 'IN')->sum('amount');
        $totalOut = $mutations->where('mutation_type', 'OUT')->sum('amount');
        $net = $totalIn - $totalOut;

        $filterSummary = [];
        if ($request->filled('search')) {
            $filterSummary[] = 'Pencarian: "' . trim($request->search) . '"';
        }
        if ($request->filled('bank_source')) {
            $filterSummary[] = 'Bank: ' . $request->bank_source;
        }
        if ($request->filled('mutation_type')) {
            $filterSummary[] = 'Tipe: ' . ($request->mutation_type === 'IN' ? 'Masuk' : 'Keluar');
        }

        $startDate = $request->start_date;
        $endDate = $request->end_date;
        if ($startDate && $endDate) {
            $filterSummary[] = 'Periode: ' . Carbon::parse($startDate)->format('d/m/Y') . ' s/d ' . Carbon::parse($endDate)->format('d/m/Y');
        } elseif ($startDate) {
            $filterSummary[] = 'Mulai: ' . Carbon::parse($startDate)->format('d/m/Y');
        } elseif ($endDate) {
            $filterSummary[] = 'Sampai: ' . Carbon::parse($endDate)->format('d/m/Y');
        } else {
            $filterSummary[] = 'Periode: Semua Waktu';
        }

        $pdf = Pdf::loadView('reports.transaction-archive-pdf', [
            'mutations' => $mutations,
            'totalIn' => $totalIn,
            'totalOut' => $totalOut,
            'net' => $net,
            'title' => 'ARSIP TRANSAKSI KEUANGAN',
            'subtitle' => implode(' | ', $filterSummary),
        ])->setPaper('a4', 'landscape');

        $filename = 'Arsip_Transaksi_' . now()->format('Ymd_His') . '.pdf';

        if ($request->input('action') === 'download') {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    private function buildArchiveQuery(Request $request)
    {
        $query = BankMutation::with(['uploader', 'journalEntry.lines.account', 'poster'])
            ->where('status', 'posted')
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        if ($request->filled('bank_source')) {
            $query->where('bank_source', $request->bank_source);
        }

        if ($request->filled('mutation_type')) {
            $query->where('mutation_type', $request->mutation_type);
        }

        $startDate = $request->start_date;
        $endDate = $request->end_date;

        if (! $startDate && ! $endDate && $request->filled('date_preset')) {
            $preset = $request->date_preset;
            $now = Carbon::now();
            if ($preset === 'today') {
                $startDate = $now->toDateString();
                $endDate = $now->toDateString();
            } elseif ($preset === 'last_7_days') {
                $startDate = $now->copy()->subDays(7)->toDateString();
                $endDate = $now->toDateString();
            } elseif ($preset === 'this_month') {
                $startDate = $now->copy()->startOfMonth()->toDateString();
                $endDate = $now->toDateString();
            } elseif ($preset === 'last_month') {
                $startDate = $now->copy()->subMonth()->startOfMonth()->toDateString();
                $endDate = $now->copy()->subMonth()->endOfMonth()->toDateString();
            }
        }

        if ($startDate) {
            $query->whereDate('date', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('date', '<=', $endDate);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                  ->orWhereHas('journalEntry', function ($journal) use ($search) {
                      $journal->where('reference', 'like', "%{$search}%")
                          ->orWhere('description', 'like', "%{$search}%")
                          ->orWhereHas('lines.account', function ($acc) use ($search) {
                              $acc->where('code', 'like', "%{$search}%")
                                  ->orWhere('name', 'like', "%{$search}%");
                          });
                  });
            });
        }

        return $query;
    }

    public function import(Request $request)
    {
        $request->validate([
            'file'        => ['required', 'file', 'mimes:csv,txt', 'mimetypes:text/csv,text/plain'],
            'bank_source' => ['nullable', 'in:AUTO,BCA,MANDIRI,JENIUS'],
        ], [
            'file.mimes' => 'File harus berformat CSV. Jika Anda menggunakan Excel, silakan pilih "Save As" -> "CSV (Comma delimited)".'
        ]);

        $file = $request->file('file');
        $path = $file->store('temp_imports', 'public');
        $fullPath = Storage::disk('public')->path($path);

        $parser = new BankMutationParserService();
        $records = $parser->parse($fullPath, $request->input('bank_source', 'AUTO'));

        if ($parser->errors() !== []) {
            Storage::disk('public')->delete($path);
            $errors = $parser->errors();
            $shown = array_slice($errors, 0, 5);
            $more = count($errors) > 5 ? ' (dan ' . (count($errors) - 5) . ' baris lainnya)' : '';

            return back()->with('error', 'Import dibatalkan, tidak ada data yang disimpan. ' . implode(' | ', $shown) . $more);
        }

        if (empty($records)) {
            return back()->with('error', 'Tidak ada data mutasi yang berhasil dibaca dari file tersebut.');
        }

        $count = 0;
        foreach ($records as $item) {
            BankMutation::create([
                'date'          => $item['date'],
                'description'   => $item['description'],
                'amount'        => $item['amount'],
                'bank_source'   => $item['bank_source'],
                'mutation_type' => $item['mutation_type'],
                'status'        => 'pending',
                'source_type'   => 'excel',
                'uploaded_by'   => auth()->id(),
            ]);
            $count++;
        }

        Storage::disk('public')->delete($path);

        $message = "Berhasil mengimpor {$count} data mutasi bank.";
        if ($notices = $parser->notices()) {
            $message .= ' Nominal yang nolnya hilang di Excel sudah dikali 1.000, mohon cocokkan dengan Jenius: '
                . implode(' | ', array_slice($notices, 0, 10))
                . (count($notices) > 10 ? ' (dan ' . (count($notices) - 10) . ' baris lainnya)' : '');
        }

        return back()->with('success', $message);
    }

    /**
     * Template Excel untuk mutasi Jenius. Semua kolom berformat Text supaya Excel tidak
     * mengubah "5.000" menjadi 5 atau "2 NOV 2026" menjadi "02-Nov" saat mutasi ditempel.
     */
    public function jeniusTemplate()
    {
        $spreadsheet = new Spreadsheet();

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Mutasi Jenius');
        $sheet->fromArray(['Tanggal', 'Deskripsi', 'Debit', 'Kredit', 'Saldo'], null, 'A1');
        $sheet->getStyle('A1:E1')->getFont()->setBold(true);
        $sheet->getStyle('A1:E2000')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        foreach (['A' => 16, 'B' => 40, 'C' => 16, 'D' => 16, 'E' => 18] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A2');

        $guide = $spreadsheet->createSheet();
        $guide->setTitle('Petunjuk');
        $guide->fromArray(array_map(fn ($line) => [$line], [
            'Cara mengisi template mutasi Jenius',
            '',
            '1. Salin (copy) mutasi dari Jenius seperti biasa.',
            '2. Di sheet "Mutasi Jenius", klik sel A2 (baris pertama di bawah judul kolom).',
            '3. Tempel dengan Paste Special supaya format Text template tidak tertimpa:',
            '   Mac: Edit > Paste and Match Formatting (Option+Shift+Command+V).',
            '   Windows: klik kanan > Paste Options > Keep Text Only (Pertahankan Teks Saja).',
            '4. Cek angka dan tanggal tetap sama seperti di Jenius: 5.000 tetap 5.000, 2 NOV 2026 tetap 2 NOV 2026.',
            '   Tidak perlu menambah angka nol atau menghapus titik/koma.',
            '5. Hapus baris lain yang bukan mutasi jika ada. Garis pemisah tanggal (-----) boleh dibiarkan.',
            '6. Buka sheet "Mutasi Jenius", lalu File > Save As > format CSV UTF-8.',
            '7. Di Finlog: Mutasi Bank > Import CSV > pilih format "Jenius" > unggah file CSV.',
            '',
            'Finlog menolak seluruh file (tidak ada yang tersimpan) jika ada angka yang rusak, tanggal tanpa tahun,',
            'atau saldo yang tidak cocok dengan hitungan transaksi. Pesan error menyebut baris yang perlu diperiksa.',
        ]), null, 'A1');
        $guide->getStyle('A1')->getFont()->setBold(true);
        $guide->getColumnDimension('A')->setWidth(110);

        // Excel menyimpan sheet yang aktif saat Save As CSV.
        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'Template_Mutasi_Jenius.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'date'          => ['required', 'date'],
            'bank_source'   => ['required', 'string'],
            'mutation_type' => ['required', 'in:IN,OUT'],
            'amount'        => ['required', 'numeric', 'min:0'],
            'description'   => ['required', 'string'],
        ]);

        $validated['bank_source'] = strtoupper($validated['bank_source']);
        $validated['status'] = 'pending';
        $validated['source_type'] = 'manual';
        $validated['uploaded_by'] = auth()->id();

        BankMutation::create($validated);

        return back()->with('success', 'Berhasil menambahkan transaksi/mutasi manual.');
    }

    public function update(Request $request, BankMutation $bankMutation)
    {
        if ($bankMutation->source_type !== 'manual') {
            return back()->with('error', 'Hanya mutasi manual yang dapat diedit.');
        }
        
        if ($bankMutation->status !== 'pending') {
            return back()->with('error', 'Mutasi yang sudah diproses tidak dapat diedit.');
        }

        $validated = $request->validate([
            'date'          => ['required', 'date'],
            'bank_source'   => ['required', 'string'],
            'mutation_type' => ['required', 'in:IN,OUT'],
            'amount'        => ['required', 'numeric', 'min:0'],
            'description'   => ['required', 'string'],
        ]);

        $validated['bank_source'] = strtoupper($validated['bank_source']);

        $bankMutation->update($validated);

        return back()->with('success', 'Berhasil memperbarui transaksi/mutasi manual.');
    }

    public function generateDraft(BankMutation $bankMutation)
    {
        try {
            $service = app(BankMutationService::class);
            $service->draftJournalEntry($bankMutation, auth()->id());

            return back()->with('success', 'Draft Jurnal berhasil dibuat dari Mutasi Bank.');
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal membuat draft jurnal: ' . $e->getMessage());
        }
    }

    public function matchApi(BankMutation $bankMutation)
    {
        $service = app(BankMutationService::class);
        $service->matchWithApi($bankMutation, auth()->id());

        return back()->with('success', 'Berhasil mencocokkan mutasi bank dengan invoice (Match API).');
    }

    public function bulkGenerateDraft(Request $request)
    {
        $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['exists:bank_mutations,id'],
        ]);

        $service = app(BankMutationService::class);
        $count = 0;

        foreach ($request->ids as $id) {
            $mutation = BankMutation::find($id);
            if ($mutation && $mutation->status === 'pending') {
                try {
                    $service->draftJournalEntry($mutation, auth()->id());
                    $count++;
                } catch (\Exception $e) {
                    // continue with next
                }
            }
        }

        return back()->with('success', "Berhasil membuat {$count} draft jurnal dari mutasi bank terpilih.");
    }

    public function bulkMatchApi(Request $request)
    {
        $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['exists:bank_mutations,id'],
        ]);

        $service = app(BankMutationService::class);
        $count = 0;

        foreach ($request->ids as $id) {
            $mutation = BankMutation::find($id);
            if ($mutation && $mutation->status === 'pending') {
                $service->matchWithApi($mutation, auth()->id());
                $count++;
            }
        }

        return back()->with('success', "Berhasil mencocokkan {$count} mutasi bank terpilih (Match API).");
    }

    public function bulkDelete(Request $request)
    {
        $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['exists:bank_mutations,id'],
        ]);

        $count = 0;
        foreach ($request->ids as $id) {
            $mutation = BankMutation::find($id);
            if ($mutation && $mutation->status !== 'posted') {
                $mutation->delete();
                $count++;
            }
        }

        return back()->with('success', "Berhasil menghapus {$count} data mutasi bank.");
    }

    public function destroy(BankMutation $bankMutation)
    {
        if ($bankMutation->status === 'posted') {
            return back()->with('error', 'Transaksi yang sudah diarsipkan (Jurnal Final) tidak dapat dihapus.');
        }

        $bankMutation->delete();

        return back()->with('success', 'Transaksi berhasil dihapus.');
    }
}
