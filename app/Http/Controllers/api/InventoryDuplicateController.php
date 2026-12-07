<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use Illuminate\Support\Facades\DB;

class InventoryDuplicateController extends Controller
{
    public function audits()
    {
        abort_unless(auth()->user() && auth()->user()->roles()->whereRaw('LOWER(name) IN (?, ?)', ['super-admin', 'super admin'])->exists(), 403);
        if (!\Illuminate\Support\Facades\Schema::hasTable('inventory_duplicate_audits')) {
            return response()->json(['payload'=>[], 'available'=>false]);
        }
        $rows = DB::table('inventory_duplicate_audits')->select('id','actor_id','main_id','source_id','action','created_at')->orderByDesc('id')->paginate(25);
        return response()->json(['payload'=>$rows,'available'=>true]);
    }

    public function auditDetail($id)
    {
        abort_unless(auth()->user() && auth()->user()->roles()->whereRaw('LOWER(name) IN (?, ?)', ['super-admin', 'super admin'])->exists(), 403);
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('inventory_duplicate_audits'), 404);
        $row = DB::table('inventory_duplicate_audits')->where('id', $id)->first();
        abort_unless($row, 404);
        $snapshot = json_decode($row->before_snapshot, true);
        unset($row->before_snapshot);
        return response()->json(['payload'=>$row,'snapshot'=>$snapshot]);
    }

    public function index()
    {
        abort_unless(auth()->user() && auth()->user()->roles()->whereRaw('LOWER(name) IN (?, ?)', ['super-admin', 'super admin'])->exists(), 403);
        $normalize = function ($value) {
            return mb_strtoupper(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u', '', $value) ?? $value, 'UTF-8');
        };
        $rows = DB::table('inventories')->whereNull('deleted_at')
            ->select('id','name','code','unit','inventory_group_id','in_stock','stock_value','avg_value')->orderBy('id')->get();
        $groups = $rows->groupBy(function ($row) use ($normalize) {
            return $normalize($row->name);
        })->filter(function ($items) { return $items->count() > 1; });
        $type = (new Inventory)->getMorphClass();
        $result = [];
        foreach ($groups as $key => $items) {
            foreach ($items as $item) {
                $active = DB::table('stock_mutations')->where('stockable_type', $type)->where('stockable_id', $item->id);
                $archive = DB::table('stock_mutations_archive')->where('stockable_type', $type)->where('stockable_id', $item->id);
                $totals = (clone $active)->whereNull('deleted_at')->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount),0) AS qty, COALESCE(SUM(total),0) AS value')->first();
                $item->active_count = (int) $totals->count;
                $item->archive_count = $archive->count();
                $item->mutation_qty = $totals->qty;
                $item->mutation_value = $totals->value;
                $item->reconciled = (string) $item->in_stock === (string) $totals->qty && (string) $item->stock_value === (string) $totals->value;
                $item->empty_candidate = (int) $item->in_stock === 0 && (int) $item->stock_value === 0 && (int) $item->avg_value === 0 && $active->count() === 0 && $item->archive_count === 0;
                $item->accounts = DB::table((new \App\Models\Account)->getTable())->where('morphed_type', $type)->where('morphed_id', $item->id)->select('id','code','balance')->get();
                $transactions = DB::table((new \App\Models\AccountTransaction)->getTable());
                $accountIds = $item->accounts->pluck('id')->all();
                $item->account_transaction_count = (clone $transactions)->whereIn('account_id', $accountIds)->count();
                $item->journal_reference_count = (clone $transactions)
                    ->whereIn('ref_class', array_unique([$type, Inventory::class]))
                    ->where('ref_class_id', $item->id)->count();
                $item->review_blockers = [];
                if (!$item->empty_candidate) $item->review_blockers[] = 'Saldo atau riwayat mutasi tidak kosong';
                if ($item->accounts->count() !== 1) $item->review_blockers[] = 'Jumlah akun persediaan bukan satu';
                if ($item->accounts->contains(function ($account) { return $account->balance === null || (string) $account->balance !== '0'; })) $item->review_blockers[] = 'Saldo akun tidak nol';
                if ($item->account_transaction_count || $item->journal_reference_count) $item->review_blockers[] = 'Memiliki transaksi atau referensi jurnal';
                $item->empty_candidate = count($item->review_blockers) === 0;
                $item->merge_blockers = [];
                if (!$item->reconciled) $item->merge_blockers[] = 'Saldo mutasi berbeda';
                if ($item->accounts->count() !== 1) $item->merge_blockers[] = 'Akun persediaan tidak unik';
                if ($item->accounts->count() === 1) {
                    $account = $item->accounts->first();
                    $ledger = (clone $transactions)->where('account_id', $account->id)
                        ->selectRaw('COALESCE(SUM(credit),0)-COALESCE(SUM(debit),0) AS net')->first();
                    $item->ledger_balance = $ledger->net;
                    if ((string)$ledger->net !== (string)$account->balance || (int)$ledger->net !== -(int)$item->stock_value) {
                        $item->merge_blockers[] = 'Saldo jurnal, akun dan nilai stok tidak cocok';
                    }
                    if ((clone $transactions)->where('account_id', $account->id)
                        ->where(function ($q) use ($item, $type) {
                            $q->whereNull('ref_class')->orWhereNull('ref_class_id')
                              ->orWhereNotIn('ref_class', array_unique([$type, Inventory::class]))
                              ->orWhere('ref_class_id', '<>', $item->id);
                        })->exists()) $item->merge_blockers[] = 'Referensi transaksi akun tidak konsisten';
                }
                if ((int)$item->in_stock < 0 || (int)$item->stock_value < 0) $item->merge_blockers[] = 'Saldo negatif';
                if ($item->archive_count > 0) $item->merge_blockers[] = 'Arsip memerlukan pemeriksaan linkage';
                $item->merge_precheck_passed = count($item->merge_blockers) === 0;


            }
            $ids = $items->pluck('id')->all();
            $collisions = DB::table('stock_mutations')->where('stockable_type', $type)
                ->whereIn('stockable_id', $ids)->whereNull('deleted_at')->whereNotNull('journal_head_id')
                ->select('journal_head_id')->groupBy('journal_head_id')
                ->havingRaw('COUNT(DISTINCT stockable_id) > 1')->pluck('journal_head_id')->all();
            $mergeBlockers = [];
            if ($collisions) $mergeBlockers[] = 'Barang berbeda berada pada jurnal yang sama';
            if ($items->pluck('unit')->unique()->count() !== 1) $mergeBlockers[] = 'Satuan berbeda';
            if ($items->pluck('inventory_group_id')->unique()->count() !== 1) $mergeBlockers[] = 'Grup berbeda';
            if ($items->contains(function ($item) { return !$item->merge_precheck_passed; })) $mergeBlockers[] = 'Pemeriksaan saldo atau akun gagal';
            if ($items->sum('in_stock') == 0 && $items->sum('stock_value') != 0) $mergeBlockers[] = 'Stok nol dengan nilai tidak nol';
            $result[] = ['normalized_name'=>$key,'merge_blockers'=>$mergeBlockers,'shared_journal_ids'=>$collisions,'merge_precheck_passed'=>count($mergeBlockers) === 0,'items'=>$items->values(),'total_qty'=>$items->sum('in_stock'),'total_value'=>$items->sum('stock_value'),'compatible_units'=>$items->pluck('unit')->unique()->count() === 1,'compatible_groups'=>$items->pluck('inventory_group_id')->unique()->count() === 1];
        }
        return response()->json(['payload'=>$result,'read_only'=>true]);
    }

    public function requestApproval(\Illuminate\Http\Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->roles()->whereRaw('LOWER(name) IN (?, ?)', ['super-admin', 'super admin'])->exists(), 403);
        $data = $request->validate(['main_id'=>'required|integer|min:1','source_id'=>'required|integer|min:1|different:main_id','action'=>'sometimes|in:soft_delete,merge']);
        $action = $data['action'] ?? 'soft_delete';
        $groups = $this->index()->getData(true)['payload'];
        $pair = null;
        foreach ($groups as $group) {
            $items = collect($group['items'])->keyBy('id');
            if ($items->has($data['main_id']) && $items->has($data['source_id'])) {
                $pair = [$items->get($data['main_id']), $items->get($data['source_id'])];
                break;
            }
        }
        abort_unless($pair && ($action === 'merge' ? ($group['merge_precheck_passed'] && count($group['items']) === 2) : $pair[1]['empty_candidate']) && $pair[0]['reconciled']
            && $pair[0]['unit'] === $pair[1]['unit']
            && $pair[0]['inventory_group_id'] === $pair[1]['inventory_group_id'], 422, 'Pasangan barang belum memenuhi syarat penonaktifan.');
        $email = config('services.receive_approval.email');
        abort_unless(filter_var($email, FILTER_VALIDATE_EMAIL), 503, 'Email persetujuan admin belum dikonfigurasi.');
        $key = 'inventory-duplicate-approval:'.auth()->id();
        $cache = \Illuminate\Support\Facades\Cache::store();
        return $cache->lock($key.':verify', 120)->block(5, function () use ($cache, $key, $data, $pair, $email, $action) {
            abort_unless($cache->add($key.':cooldown', true, 60), 429, 'Tunggu 60 detik sebelum meminta kode baru.');
            $cache->forget($key);
            $otp = (string) random_int(100000, 999999);
            $message = "Permintaan ".$action." barang duplikat (belum dieksekusi).\n"
                ."Barang utama: #".$pair[0]['id']." ".$pair[0]['name']."\n"
                ."Barang dinonaktifkan: #".$pair[1]['id']." ".$pair[1]['name']."\n"
                ."Kode OTP: ".$otp."\nBerlaku 1 jam. Jangan bagikan jika tidak menyetujui tindakan ini.";
            \Illuminate\Support\Facades\Mail::raw($message, function ($mail) use ($email) {
                $mail->to($email)->subject('OTP Penonaktifan Barang Duplikat');
            });
            $cache->put($key, ['action'=>$action,'hash'=>\Illuminate\Support\Facades\Hash::make($otp),'main_id'=>(int)$data['main_id'],'source_id'=>(int)$data['source_id'],'snapshot'=>hash('sha256',json_encode($pair)),'attempts'=>0,'expires_at'=>time()+3600], 3600);
            return response()->json(['message'=>'OTP dikirim ke email admin. Eksekusi belum tersedia.','expires_in'=>3600]);
        });
    }

    public function verifyApproval(\Illuminate\Http\Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->roles()->whereRaw('LOWER(name) IN (?, ?)', ['super-admin', 'super admin'])->exists(), 403);
        $data = $request->validate(['main_id'=>'required|integer|min:1','source_id'=>'required|integer|min:1|different:main_id','otp'=>'required|digits:6','action'=>'sometimes|in:soft_delete,merge']);
        $key = 'inventory-duplicate-approval:'.auth()->id();
        $cache = \Illuminate\Support\Facades\Cache::store();
        return $cache->lock($key.':verify', 120)->block(5, function () use ($cache, $key, $data) {
            $approval = $cache->get($key);
            abort_unless($approval && ($approval['action'] ?? 'soft_delete') === ($data['action'] ?? 'soft_delete') && $approval['main_id'] === (int)$data['main_id'] && $approval['source_id'] === (int)$data['source_id'], 422, 'Persetujuan tidak ditemukan atau sudah kedaluwarsa.');
            abort_unless(($approval['expires_at'] ?? 0) > time(), 422, 'OTP kedaluwarsa.');
            if (!\Illuminate\Support\Facades\Hash::check((string)$data['otp'], $approval['hash'])) {
                $approval['attempts']++;
                if ($approval['attempts'] >= 3) $cache->forget($key);
                else $cache->put($key, $approval, max(1, $approval['expires_at'] - time()));
                abort(422, 'OTP salah. Maksimal tiga percobaan.');
            }
            $pair = null;
            foreach ($this->index()->getData(true)['payload'] as $group) {
                $items = collect($group['items'])->keyBy('id');
                if ($items->has($data['main_id']) && $items->has($data['source_id'])) {
                    $pair = [$items->get($data['main_id']), $items->get($data['source_id'])];
                    break;
                }
            }
            $cache->forget($key);
            abort_unless($pair && hash_equals($approval['snapshot'], hash('sha256', json_encode($pair))), 409, 'Data barang berubah. Minta OTP baru.');
            if (!app()->environment('local', 'testing') || DB::connection()->getDatabaseName() !== 'gudangsjs_testing') {
                return response()->json(['message'=>'OTP valid. Uji verifikasi saja; tidak ada barang yang dinonaktifkan.','executed'=>false]);
            }
            if (($data['action'] ?? 'soft_delete') === 'merge') {
                abort_unless($group['merge_precheck_passed'] && count($group['items']) === 2, 409, 'Pemeriksaan merge gagal.');
                $result = app(\App\Services\InventoryDuplicateMerge::class)->merge((int)$data['main_id'], (int)$data['source_id']);
                return response()->json(['message'=>'Merge berhasil pada database testing.','executed'=>true,'payload'=>$result]);
            }
            return DB::transaction(function () use ($data, $approval) {
                $ids = [(int)$data['main_id'], (int)$data['source_id']];
                $locked = DB::table('inventories')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get();
                abort_unless($locked->count() === 2, 409, 'Barang sudah berubah.');
                $pair = null;
                foreach ($this->index()->getData(true)['payload'] as $group) {
                    $items = collect($group['items'])->keyBy('id');
                    if ($items->has($ids[0]) && $items->has($ids[1])) {
                        $pair = [$items->get($ids[0]), $items->get($ids[1])];
                        break;
                    }
                }
                abort_unless($pair && $pair[1]['empty_candidate'] && $pair[0]['reconciled']
                    && $pair[0]['unit'] === $pair[1]['unit']
                    && $pair[0]['inventory_group_id'] === $pair[1]['inventory_group_id']
                    && hash_equals($approval['snapshot'], hash('sha256', json_encode($pair))), 409, 'Data berubah atau tidak memenuhi syarat.');
                $now = now();
                // Bypass model cascade: no mutation or accounting row is modified.
                $changed = DB::table('inventories')->where('id', $ids[1])->whereNull('deleted_at')
                    ->where('in_stock', 0)->where('stock_value', 0)->where('avg_value', 0)
                    ->update(['deleted_at'=>$now,'updated_at'=>$now]);
                abort_unless($changed === 1, 409, 'Penonaktifan gagal.');
                DB::table('inventory_duplicate_audits')->insert([
                    'actor_id'=>auth()->id(),'main_id'=>$ids[0],'source_id'=>$ids[1],
                    'action'=>'soft_delete_empty','before_snapshot'=>json_encode($pair, JSON_THROW_ON_ERROR),
                    'created_at'=>$now,
                ]);
                return response()->json(['message'=>'Barang kosong dinonaktifkan pada database testing.','executed'=>true]);
            });
        });
    }
}
