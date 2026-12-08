<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun bank untuk mutasi Jenius (bank_source JENIUS dipetakan ke 1122).
 */
return new class extends Migration
{
    public function up(): void
    {
        $parentId = DB::table('accounts')->where('code', '1100')->whereNull('deleted_at')->value('id');

        // Database baru: COA belum diisi, AccountSeeder yang membuat 1122.
        if (! $parentId) {
            return;
        }

        $existing = DB::table('accounts')->where('code', '1122')->first();

        if ($existing) {
            if ($existing->deleted_at === null && stripos($existing->name, 'jenius') !== false) {
                return;
            }

            throw new RuntimeException(
                "Kode akun 1122 sudah dipakai oleh \"{$existing->name}\""
                .($existing->deleted_at ? ' (terhapus)' : '')
                .'. Mutasi Jenius dipetakan ke 1122, jadi bereskan akun tersebut dulu sebelum migrasi ini dijalankan.'
            );
        }

        DB::table('accounts')->insert([
            'code' => '1122',
            'name' => 'Bank Jenius',
            'type' => 'Aset',
            'normal_balance' => 'Debet',
            'report_category' => 'Neraca',
            'cash_flow_category' => 'Operasi',
            'parent_id' => $parentId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $account = DB::table('accounts')->where('code', '1122')->where('name', 'Bank Jenius')->first();

        if ($account && ! DB::table('journal_entry_lines')->where('account_id', $account->id)->exists()) {
            DB::table('accounts')->where('id', $account->id)->delete();
        }
    }
};
