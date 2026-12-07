<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Account;
use App\Models\AccountTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Testing-only merge engine. Caller must provide OTP authorization and
 * a fresh, locked precheck. Not exposed by any route.
 */
class InventoryDuplicateMerge
{
    public function merge(int $mainId, int $sourceId): array
    {
        abort_unless(app()->environment('local', 'testing') && DB::connection()->getDatabaseName() === 'gudangsjs_testing', 403);
        abort_unless($mainId !== $sourceId, 422);
        return DB::transaction(function () use ($mainId, $sourceId) {
            $ids = [$mainId, $sourceId];
            $rows = DB::table('inventories')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($rows->count() === 2, 409);
            $main = $rows[$mainId]; $source = $rows[$sourceId];
            $normalize = function ($name) { return mb_strtoupper(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u', '', $name), 'UTF-8'); };
            abort_unless($normalize($main->name) === $normalize($source->name) && $main->unit === $source->unit && $main->inventory_group_id === $source->inventory_group_id, 422);
            $type = (new Inventory)->getMorphClass();
            $stock = DB::table('stock_mutations')->where('stockable_type', $type)->whereIn('stockable_id', $ids);
            $mutations = (clone $stock)->lockForUpdate()->get();
            abort_unless(!DB::table('stock_mutations_archive')->where('stockable_type', $type)->whereIn('stockable_id', $ids)->exists(), 409, 'Arsip belum didukung.');
            abort_unless(!$mutations->contains(function ($m) { return $m->deleted_at !== null; }), 409, 'Mutasi terhapus memerlukan pemeriksaan.');
            abort_unless(!$mutations->groupBy('journal_head_id')->contains(function ($g) { return $g->first()->journal_head_id !== null && $g->pluck('stockable_id')->unique()->count() > 1; }), 409, 'Konflik jurnal.');
            $accounts = DB::table((new Account)->getTable())->where('morphed_type', $type)->whereIn('morphed_id', $ids)->orderBy('id')->lockForUpdate()->get()->groupBy('morphed_id');
            $txTable = (new AccountTransaction)->getTable();
            $accountIds = [];
            foreach ($ids as $id) {
                $item = $rows[$id]; $lines = $mutations->where('stockable_id', $id);
                abort_unless($item->in_stock >= 0 && $item->stock_value >= 0 && $lines->sum('amount') == $item->in_stock && $lines->sum('total') == $item->stock_value, 409, 'Saldo stok berbeda.');
                abort_unless(isset($accounts[$id]) && $accounts[$id]->count() === 1, 409);
                $account = $accounts[$id]->first(); $accountIds[$id] = $account->id;
                $tx = DB::table($txTable)->where('account_id', $account->id)->lockForUpdate()->get();
                abort_unless(!$tx->contains(function ($t) use ($id, $type) { return $t->ref_class !== $type || (string)$t->ref_class_id !== (string)$id; }), 409, 'Referensi akun berbeda.');
                abort_unless($tx->sum('credit') - $tx->sum('debit') == $account->balance && $account->balance == -$item->stock_value, 409, 'Saldo akun berbeda.');
            }
            abort_unless($accounts[$mainId]->first()->currency === $accounts[$sourceId]->first()->currency && $accounts[$mainId]->first()->ledger_id === $accounts[$sourceId]->first()->ledger_id, 409, 'Mata uang atau ledger berbeda.');
            $qty = $main->in_stock + $source->in_stock; $value = $main->stock_value + $source->stock_value;
            abort_unless($qty > 0 || $value == 0, 409);
            $before = ['inventories'=>$rows,'accounts'=>$accounts,'mutations'=>$mutations,'transactions'=>DB::table($txTable)->whereIn('account_id', array_values($accountIds))->orWhere(function ($q) use ($type,$sourceId) { $q->where('ref_class',$type)->where('ref_class_id',$sourceId); })->lockForUpdate()->get()];
            (clone $stock)->where('stockable_id',$sourceId)->update(['stockable_id'=>$mainId]);
            DB::table($txTable)->where('account_id',$accountIds[$sourceId])->update(['account_id'=>$accountIds[$mainId]]);
            DB::table($txTable)->where('ref_class',$type)->where('ref_class_id',$sourceId)->update(['ref_class_id'=>$mainId]);
            DB::table('inventories')->where('id',$mainId)->update(['in_stock'=>$qty,'stock_value'=>$value,'avg_value'=>$qty > 0 ? (int)round($value/$qty) : 0,'updated_at'=>now()]);
            DB::table('inventories')->where('id',$sourceId)->update(['in_stock'=>0,'stock_value'=>0,'avg_value'=>0,'deleted_at'=>now(),'updated_at'=>now()]);
            foreach ($accountIds as $accountId) Account::findOrFail($accountId)->resetCurrentBalances();
            $after = DB::table('inventories')->whereIn('id',$ids)->get();
            abort_unless((clone $stock)->sum('amount') == $qty && (clone $stock)->sum('total') == $value && !(clone $stock)->where('stockable_id',$sourceId)->exists(), 409);
            abort_unless(Account::findOrFail($accountIds[$mainId])->getRawOriginal('balance') == -$value && Account::findOrFail($accountIds[$sourceId])->getRawOriginal('balance') == 0, 409);
            DB::table('inventory_duplicate_audits')->insert(['actor_id'=>auth()->id(),'main_id'=>$mainId,'source_id'=>$sourceId,'action'=>'merge_testing','before_snapshot'=>json_encode(['before'=>$before,'after'=>$after],JSON_THROW_ON_ERROR),'created_at'=>now()]);
            return ['main_id'=>$mainId,'source_id'=>$sourceId,'qty'=>$qty,'value'=>$value];
        });
    }
}
