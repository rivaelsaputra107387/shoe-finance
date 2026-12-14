<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankMutation;
use App\Models\User;
use App\Services\BankMutationParserService;
use App\Services\BankMutationService;
use Database\Seeders\AccountSeeder;
use Database\Seeders\FiscalPeriodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class JeniusBankMutationTest extends TestCase
{
    use RefreshDatabase;

    // Format hasil copy-paste mutasi Jenius ke Excel lalu disimpan sebagai CSV (angka contoh).
    private const JENIUS_CSV = <<<'CSV'
"Tanggal","Deskripsi","Debit","Kredit","Saldo"
"2 OKT 2026","PEMASUKAN CONTOH","","1,250,000",""
"2 OKT 2026","PEMASUKAN CONTOH","","500,000","3,400,000"
"2 OKT 2026","LANGGANAN CONTOH","1,250,000","",""
"------------","","","",""
"3 OKT 2026","IKLAN CONTOH","43,845","","2,106,155"
"","","","",""
CSV;

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mut').'.csv';
        file_put_contents($path, $content);

        return $path;
    }

    public function test_jenius_file_is_read_as_whole_rupiah(): void
    {
        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv(self::JENIUS_CSV), 'JENIUS');

        $this->assertSame([], $parser->errors());
        $this->assertSame(
            [
                ['2026-10-02', 1250000.0, 'IN'],
                ['2026-10-02', 500000.0, 'IN'],
                ['2026-10-02', 1250000.0, 'OUT'],
                ['2026-10-03', 43845.0, 'OUT'],
            ],
            array_map(fn ($r) => [$r['date'], $r['amount'], $r['mutation_type']], $records),
        );
        $this->assertSame(['JENIUS'], array_values(array_unique(array_column($records, 'bank_source'))));
    }

    public function test_original_jenius_dot_format_is_read_the_same(): void
    {
        $dotted = strtr(self::JENIUS_CSV, [
            '1,250,000' => '1.250.000', '500,000' => '500.000', '3,400,000' => '3.400.000',
            '43,845' => '43.845', '2,106,155' => '2.106.155',
        ]);

        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv($dotted), 'JENIUS');

        $this->assertSame([], $parser->errors());
        $this->assertSame([1250000.0, 500000.0, 1250000.0, 43845.0], array_column($records, 'amount'));
    }

    public function test_amounts_with_zeros_lost_in_excel_are_multiplied_by_1000(): void
    {
        // Excel menyimpan "43.850" sebagai 43.85 dan "5.000" sebagai 5.
        $csv = str_replace(['"43,845"', '"2,106,155"', '"500,000"'], ['"43.85"', '"2,106,150"', '"500"'], self::JENIUS_CSV);

        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv($csv), 'JENIUS');

        $this->assertSame([], $parser->errors());
        $this->assertSame([1250000.0, 500000.0, 1250000.0, 43850.0], array_column($records, 'amount'));
        $this->assertCount(2, $parser->notices());
        $this->assertStringContainsString('500 dibaca Rp 500.000', $parser->notices()[0]);
        $this->assertStringContainsString('43.85 dibaca Rp 43.850', $parser->notices()[1]);
    }

    public function test_large_amount_with_trailing_zeros_lost_is_restored(): void
    {
        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv(str_replace(['"1,250,000","",""', '"3,400,000"', '"2,106,155"'], ['"1.250.0","",""', '"3,400,000"', '"2,106,155"'], self::JENIUS_CSV)), 'JENIUS');

        $this->assertSame([], $parser->errors());
        $this->assertSame(1250000.0, $records[2]['amount']);
        $this->assertStringContainsString('1.250.0 dibaca Rp 1.250.000', $parser->notices()[0]);
    }

    public function test_wrongly_multiplied_amount_is_caught_by_the_saldo_check(): void
    {
        $parser = new BankMutationParserService;
        $parser->parse($this->csv(str_replace('"43,845"', '"44"', self::JENIUS_CSV)), 'JENIUS');

        $this->assertCount(1, $parser->errors());
        $this->assertStringContainsString('Baris 6', $parser->errors()[0]);
    }

    public function test_saldo_that_does_not_match_the_transactions_is_rejected(): void
    {
        $parser = new BankMutationParserService;
        $parser->parse($this->csv(str_replace('"43,845"', '"43,854"', self::JENIUS_CSV)), 'JENIUS');

        $this->assertCount(1, $parser->errors());
        $this->assertStringContainsString('Baris 6', $parser->errors()[0]);
        $this->assertStringContainsString('dari baris 3', $parser->errors()[0]);
        $this->assertStringContainsString('selisih Rp 9', $parser->errors()[0]);
    }

    public function test_date_without_year_uses_the_current_year(): void
    {
        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv(str_replace('"3 OKT 2026"', '"03-Oct"', self::JENIUS_CSV)), 'JENIUS');

        $this->assertSame([], $parser->errors());
        $this->assertSame(now()->year.'-10-03', $records[3]['date']);
    }

    public function test_jenius_style_file_is_rejected_unless_jenius_is_chosen(): void
    {
        foreach (['AUTO', 'MANDIRI'] as $source) {
            foreach ([self::JENIUS_CSV, str_replace('1,250,000', '1.250.000', self::JENIUS_CSV)] as $file) {
                $parser = new BankMutationParserService;
                $parser->parse($this->csv($file), $source);

                $this->assertNotEmpty($parser->errors(), $source);
                $this->assertStringContainsString('Jenius', $parser->errors()[0]);
            }
        }
    }

    public function test_mandiri_and_bca_files_are_read_as_before(): void
    {
        $mandiri = "Tanggal,Deskripsi,Debit,Kredit,Saldo\n"
            ."8/1/26 9:13,TRANSFER CONTOH,\"350,109.00\",0.00,\"7,804,522.49\"\n"
            ."8/1/26 9:15,BIFAST CONTOH,0,\"240,406.00\",\"8,044,928.49\"\n";
        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv($mandiri), 'AUTO');

        $this->assertSame([], $parser->errors());
        $this->assertSame(
            [[350109.0, 'OUT', 'MANDIRI'], [240406.0, 'IN', 'MANDIRI']],
            array_map(fn ($r) => [$r['amount'], $r['mutation_type'], $r['bank_source']], $records),
        );

        $bca = "Tanggal,Keterangan,Cabang,Jumlah,Saldo\n"
            ."01/10/2026,TRSF E-BANKING CONTOH,0000,\"1,500,000.00 CR\",\"2,000,000.00\"\n";
        $parser = new BankMutationParserService;
        $records = $parser->parse($this->csv($bca), 'AUTO');

        $this->assertSame([], $parser->errors());
        $this->assertSame([[1500000.0, 'IN', 'BCA']], array_map(fn ($r) => [$r['amount'], $r['mutation_type'], $r['bank_source']], $records));
    }

    public function test_import_saves_jenius_mutations_and_maps_them_to_account_1122(): void
    {
        $this->withoutVite();
        $this->seed([RolePermissionSeeder::class, FiscalPeriodSeeder::class, AccountSeeder::class]);
        $finance = User::factory()->create()->assignRole('finance');

        $this->actingAs($finance)
            ->post(route('bank-mutations.import'), [
                'bank_source' => 'JENIUS',
                'file' => UploadedFile::fake()->createWithContent('jenius.csv', self::JENIUS_CSV),
            ])
            ->assertSessionHas('success', fn ($message) => ! str_contains($message, 'dikali 1.000'));

        $this->assertSame(4, BankMutation::where('bank_source', 'JENIUS')->count());
        $this->assertEqualsWithDelta(3043845, (float) BankMutation::sum('amount'), 0.001);

        $method = new \ReflectionMethod(BankMutationService::class, 'getBankAccountId');
        $this->assertSame(
            Account::where('code', '1122')->value('id'),
            $method->invoke(app(BankMutationService::class), 'JENIUS'),
        );
    }

    public function test_import_saves_nothing_when_a_row_is_broken(): void
    {
        $this->withoutVite();
        $this->seed([RolePermissionSeeder::class, FiscalPeriodSeeder::class, AccountSeeder::class]);
        $finance = User::factory()->create()->assignRole('finance');

        $this->actingAs($finance)
            ->post(route('bank-mutations.import'), [
                'bank_source' => 'JENIUS',
                'file' => UploadedFile::fake()->createWithContent('jenius.csv', str_replace('"43,845"', '"43.85"', self::JENIUS_CSV)),
            ])
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'Import dibatalkan'));

        $this->assertSame(0, BankMutation::count());
    }

    public function test_jenius_template_has_text_columns(): void
    {
        $this->withoutVite();
        $this->seed([RolePermissionSeeder::class, FiscalPeriodSeeder::class, AccountSeeder::class]);
        $finance = User::factory()->create()->assignRole('finance');

        $response = $this->actingAs($finance)->get(route('bank-mutations.template.jenius'));
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getSheet(0);

        $this->assertSame('Mutasi Jenius', $sheet->getTitle());
        $this->assertSame(['Tanggal', 'Deskripsi', 'Debit', 'Kredit', 'Saldo'], $sheet->rangeToArray('A1:E1')[0]);
        foreach (['A2', 'C2', 'D500', 'E2000'] as $cell) {
            $this->assertSame('@', $sheet->getStyle($cell)->getNumberFormat()->getFormatCode(), $cell);
        }
    }

    public function test_migration_adds_bank_jenius_to_an_existing_chart_of_accounts(): void
    {
        $this->seed(AccountSeeder::class);
        Account::where('code', '1122')->forceDelete();
        $migration = require database_path('migrations/2026_12_08_000001_add_bank_jenius_account.php');

        $migration->up();
        $migration->up();

        $account = Account::where('code', '1122')->firstOrFail();
        $this->assertSame('Bank Jenius', $account->name);
        $this->assertSame(Account::where('code', '1100')->value('id'), $account->parent_id);
        $this->assertSame(1, DB::table('accounts')->where('code', '1122')->count());
    }

    public function test_migration_refuses_when_1122_belongs_to_another_account(): void
    {
        $this->seed(AccountSeeder::class);
        Account::where('code', '1122')->update(['name' => 'Bank Lain']);
        $migration = require database_path('migrations/2026_12_08_000001_add_bank_jenius_account.php');

        $this->expectException(\RuntimeException::class);
        $migration->up();
    }
}
