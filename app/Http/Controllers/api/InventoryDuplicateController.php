<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use Illuminate\Support\Facades\DB;

class InventoryDuplicateController extends Controller
{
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
            }
            $result[] = ['normalized_name'=>$key,'items'=>$items->values(),'total_qty'=>$items->sum('in_stock'),'total_value'=>$items->sum('stock_value'),'compatible_units'=>$items->pluck('unit')->unique()->count() === 1,'compatible_groups'=>$items->pluck('inventory_group_id')->unique()->count() === 1];
        }
        return response()->json(['payload'=>$result,'read_only'=>true]);
    }
}
