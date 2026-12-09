<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReportController extends Controller
{
    /**
     * الدالة الرئيسية للوحة متابعة مركز الذهب (مبيعات + مشتريات)
     */
    public function goldCenterDashboard(Request $request)
    {
        try {
            $companyId = $request->input('company_id') ?? auth()->user()?->company_id;
            $branchId  = $request->input('branch_id') ?? auth()->user()?->branch_id;
            $mode      = $request->input('mode', 'all'); // all | sales | purchases
            $dateFrom  = $request->input('date_from');
            $dateTo    = $request->input('date_to');

            $settings    = $this->getCompanySettings($companyId);
            $karatsMap   = $this->getKaratsMap($companyId);
            $contactsMap = $this->getContactsMap($companyId);
            $settlement  = $this->getSettlementAccountsMap($companyId);

            $salesCoveredByKarat = ($mode === 'all' || $mode === 'sales')
                ? $this->fetchCoveredWeightByKarat(
                    $companyId,
                    $branchId,
                    $dateFrom,
                    $dateTo,
                    $settlement['sales_gold_account_id'],
                    'debit'
                )
                : [];

            $purchaseCoveredByKarat = ($mode === 'all' || $mode === 'purchases')
                ? $this->fetchCoveredWeightByKarat(
                    $companyId,
                    $branchId,
                    $dateFrom,
                    $dateTo,
                    $settlement['purchase_gold_account_id'],
                    'credit'
                )
                : [];

            $salesRows = ($mode === 'all' || $mode === 'sales')
                ? $this->fetchSalesClosings($companyId, $branchId, $dateFrom, $dateTo, $karatsMap, $contactsMap)
                : [];

            $purchaseRows = ($mode === 'all' || $mode === 'purchases')
                ? $this->fetchPurchaseClosings($companyId, $branchId, $dateFrom, $dateTo, $karatsMap, $contactsMap)
                : [];

            $merged = array_merge($salesRows, $purchaseRows);

            $afterDays      = (int) ($settings->wage_notify_after_days ?? 0);
            $afterHours     = (int) ($settings->wage_notify_after_hours ?? 0);
            $thresholdHours = ($afterDays * 24) + $afterHours;
            $now            = Carbon::now();

            $requiredWeight = 0.0;
            $totalAmountSum = 0.0;
            $overdueCount   = 0;
            $byKarat        = [];

            foreach ($merged as $row) {
                $weight = (float) $row['weight'];
                $amount = (float) $row['total_amount'];

                $totalAmountSum += $amount;
                $requiredWeight += $weight;

                $ageHours = !empty($row['doc_date'])
                    ? Carbon::parse($row['doc_date'])->diffInHours($now, false)
                    : 0;

                $isOverdue = ($thresholdHours > 0 && $ageHours >= max(0, $ageHours) && $ageHours >= $thresholdHours);
                if ($isOverdue) {
                    $overdueCount++;
                }

                $kId   = $row['karat_id'] ?? 'unknown';
                $kName = $row['karat_name'];

                if (!isset($byKarat[$kId])) {
                    $byKarat[$kId] = [
                        'key'             => (string) $kId,
                        'karat_id'        => $row['karat_id'],
                        'karat_name'      => $kName,
                        'required_weight' => 0.0,
                        'covered_weight'  => 0.0,
                        'remaining_weight'=> 0.0,
                        'total_weight'    => 0.0,
                        'total_amount'    => 0.0,
                        'count'           => 0,
                        'latest_date'     => $row['doc_date'],
                        'contact_name'    => $row['contact_name'],
                        'gram_price'      => $row['gram_price'],
                    ];
                }

                $byKarat[$kId]['total_weight']    += $weight;
                $byKarat[$kId]['required_weight'] += $weight;
                $byKarat[$kId]['total_amount']    += $amount;
                $byKarat[$kId]['count']++;

                if (!empty($row['doc_date']) && (empty($byKarat[$kId]['latest_date']) || $row['doc_date'] > $byKarat[$kId]['latest_date'])) {
                    $byKarat[$kId]['latest_date']  = $row['doc_date'];
                    $byKarat[$kId]['contact_name'] = $row['contact_name'];
                    $byKarat[$kId]['gram_price']   = $row['gram_price'];
                }
            }

            // دمج أي عيارات لها حركة تغطية في القيود حتى لو لم تظهر في صفوف الإغلاق
            $allKaratKeys = array_unique(array_merge(
                array_keys($byKarat),
                array_keys($salesCoveredByKarat),
                array_keys($purchaseCoveredByKarat)
            ));

            foreach ($allKaratKeys as $kKey) {
                $salesCov = (float) ($salesCoveredByKarat[$kKey] ?? 0.0);
                $purCov   = (float) ($purchaseCoveredByKarat[$kKey] ?? 0.0);
                $covW     = round($salesCov + $purCov, 3);

                if (!isset($byKarat[$kKey])) {
                    $numericKId = is_numeric($kKey) ? (int) $kKey : null;
                    $byKarat[$kKey] = [
                        'key'              => (string) $kKey,
                        'karat_id'         => $numericKId,
                        'karat_name'       => $karatsMap[$numericKId] ?? ($numericKId ? "عيار {$numericKId}" : 'غير محدد'),
                        'required_weight'  => 0.0,
                        'covered_weight'   => $covW,
                        'remaining_weight' => 0.0,
                        'total_weight'     => $covW,
                        'total_amount'     => 0.0,
                        'count'            => 0,
                        'latest_date'      => null,
                        'contact_name'     => '',
                        'gram_price'       => 0,
                    ];
                } else {
                    $byKarat[$kKey]['covered_weight']   = $covW;
                    $byKarat[$kKey]['remaining_weight'] = round(max((float) $byKarat[$kKey]['required_weight'] - $covW, 0), 3);
                }
            }

            $karatList = array_values($byKarat);
            foreach ($karatList as &$item) {
                $item['required_weight']  = round((float) $item['required_weight'], 3);
                $item['covered_weight']   = round((float) $item['covered_weight'], 3);
                $item['remaining_weight'] = round(max($item['required_weight'] - $item['covered_weight'], 0), 3);
                $item['total_weight']     = round((float) $item['total_weight'], 3);
                $item['total_amount']     = round((float) $item['total_amount'], 2);
            }
            unset($item);

            usort($karatList, function ($a, $b) {
                if ($b['required_weight'] !== $a['required_weight']) {
                    return $b['required_weight'] <=> $a['required_weight'];
                }
                return $b['covered_weight'] <=> $a['covered_weight'];
            });

            $coveredWeight   = round(array_reduce($karatList, fn($carry, $k) => $carry + (float) $k['covered_weight'], 0.0), 3);
            $remainingWeight = round(max($requiredWeight - $coveredWeight, 0), 3);

            $salesWeightSum    = array_reduce($salesRows, fn($carry, $r) => $carry + (float) $r['weight'], 0.0);
            $purchaseWeightSum = array_reduce($purchaseRows, fn($carry, $r) => $carry + (float) $r['weight'], 0.0);

            $availableKarats = [];
            foreach ($karatsMap as $id => $name) {
                $availableKarats[] = [
                    'id'   => $id,
                    'name' => $name,
                ];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => [
                        'required_weight'  => round($requiredWeight, 3),
                        'covered_weight'   => $coveredWeight,
                        'remaining_weight' => $remainingWeight,
                        'total_amount'     => round($totalAmountSum, 2),
                        'operations_count' => count($merged),
                        'overdue_count'    => $overdueCount,
                        'sales_weight'     => round($salesWeightSum, 3),
                        'purchase_weight'  => round($purchaseWeightSum, 3),
                    ],
                    'by_karat'         => $karatList,
                    'operations'       => $merged,
                    'available_karats' => $availableKarats,
                    'settings'         => [
                        'notifications_enabled'      => (bool) ($settings->notifications_enabled ?? false),
                        'notification_sound_enabled' => (bool) ($settings->notification_sound_enabled ?? false),
                        'wage_notifications_enabled' => (bool) ($settings->wage_notifications_enabled ?? false),
                        'wage_notify_after_days'     => $afterDays,
                        'wage_notify_after_hours'    => $afterHours,
                        'wage_notify_at_time'        => $settings->wage_notify_at_time ?? null,
                        'wage_notify_rule_text'      => $settings->wage_notify_rule_text ?? null,
                        'wage_notify_message'        => $settings->wage_notify_message ?? null,
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشل تحميل بيانات لوحة متابعة مركز الذهب',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * ربط حسابات التسكير ذهب من company_account_mappings بمعرفات الحسابات account_id
     */
    protected function getSettlementAccountsMap($companyId): array
    {
        $result = [
            'sales_gold_account_id'    => null,
            'purchase_gold_account_id' => null,
        ];

        if (empty($companyId) || !Schema::hasTable('company_account_mappings') || !Schema::hasTable('accounts')) {
            return $result;
        }

        $mapping = DB::table('company_account_mappings')
            ->where('company_id', $companyId)
            ->first();

        if (!$mapping) {
            return $result;
        }

        $saleAccNo     = trim((string) ($mapping->sale_gold_settlement_acc_no ?? ''));
        $purchaseAccNo = trim((string) ($mapping->purchase_gold_settlement_acc_no ?? ''));

        if ($saleAccNo !== '') {
            $result['sales_gold_account_id'] = DB::table('accounts')
                ->where('company_id', $companyId)
                ->where('acc_no', $saleAccNo)
                ->value('id');
        }

        if ($purchaseAccNo !== '') {
            $result['purchase_gold_account_id'] = DB::table('accounts')
                ->where('company_id', $companyId)
                ->where('acc_no', $purchaseAccNo)
                ->value('id');
        }

        return $result;
    }

    /**
     * حساب الوزن المغطى عبر SUM من journal_entry_details لحساب التسكير ذهب حسب العيار
     */
    protected function fetchCoveredWeightByKarat(
        $companyId,
        $branchId,
        $dateFrom,
        $dateTo,
        $accountId,
        string $side = 'debit'
    ): array {
        if (
            empty($accountId) ||
            !Schema::hasTable('journal_entry_details') ||
            !Schema::hasTable('journal_entries')
        ) {
            return [];
        }

        $column = $side === 'credit' ? 'jed.gold_credit' : 'jed.gold_debit';

        $query = DB::table('journal_entry_details as jed')
            ->join('journal_entries as je', 'je.id', '=', 'jed.journal_id')
            ->where('jed.account_id', $accountId)
            ->whereRaw("COALESCE({$column}, 0) > 0");

        if (!empty($companyId) && Schema::hasColumn('journal_entry_details', 'company_id')) {
            $query->where('jed.company_id', $companyId);
        }
        if (!empty($branchId) && Schema::hasColumn('journal_entry_details', 'branch_id')) {
            $query->where('jed.branch_id', $branchId);
        }
        if (Schema::hasColumn('journal_entries', 'status')) {
            $query->where('je.status', 'posted');
        }
        if (!empty($dateFrom) && Schema::hasColumn('journal_entries', 'journal_date')) {
            $query->whereDate('je.journal_date', '>=', $dateFrom);
        }
        if (!empty($dateTo) && Schema::hasColumn('journal_entries', 'journal_date')) {
            $query->whereDate('je.journal_date', '<=', $dateTo);
        }

        $rows = $query
            ->select(
                'jed.karat_id',
                DB::raw("COALESCE(SUM({$column}), 0) as covered_sum")
            )
            ->groupBy('jed.karat_id')
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $key = $r->karat_id ?? 'unknown';
            $map[(string) $key] = round((float) ($r->covered_sum ?? 0), 3);
        }

        return $map;
    }

    /**
     * جلب تسكيرات المبيعات من جدول sales_closing
     */
    protected function fetchSalesClosings(
        $companyId,
        $branchId,
        $dateFrom,
        $dateTo,
        array $karatsMap,
        array $contactsMap
    ): array {
        if (!Schema::hasTable('sales_closing')) {
            return [];
        }

        $query = DB::table('sales_closing');

        if (!empty($companyId) && Schema::hasColumn('sales_closing', 'company_id')) {
            $query->where('company_id', $companyId);
        }
        if (!empty($branchId) && Schema::hasColumn('sales_closing', 'branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if (!empty($dateFrom) && Schema::hasColumn('sales_closing', 'doc_date')) {
            $query->whereDate('doc_date', '>=', $dateFrom);
        }
        if (!empty($dateTo) && Schema::hasColumn('sales_closing', 'doc_date')) {
            $query->whereDate('doc_date', '<=', $dateTo);
        }

        $rows = $query->orderByDesc('id')->get();

        return $rows->map(function ($r) use ($karatsMap, $contactsMap) {
            $netW     = (float) ($r->net_weight ?? 0);
            $jewelryW = (float) ($r->jewelry_weight ?? 0);
            $weight   = $netW + $jewelryW;
            $amount   = (float) ($r->total_amount ?? $r->net_amount ?? 0);
            $kId      = $r->karat_id ?? null;

            return [
                'uid'              => 'sales-' . $r->id,
                'id'               => $r->id,
                'source_type'      => 'sales',
                'source_label'     => 'مبيعات',
                'doc_no'           => $r->doc_no ?? (string) $r->id,
                'doc_date'         => $r->doc_date ?? $r->created_at,
                'contact_id'       => $r->contact_id ?? null,
                'contact_name'     => $contactsMap[$r->contact_id] ?? '',
                'karat_id'         => $kId,
                'karat_name'       => $karatsMap[$kId] ?? ($kId ? "عيار {$kId}" : 'غير محدد'),
                'net_weight'       => round($netW, 3),
                'jewelry_weight'   => round($jewelryW, 3),
                'weight'           => round($weight, 3),
                'gram_price'       => (float) ($r->gram_price ?? 0),
                'net_amount'       => round((float) ($r->net_amount ?? 0), 2),
                'jewelry_amount'   => round((float) ($r->jewelry_amount ?? 0), 2),
                'total_amount'     => round($amount, 2),
                'transaction_type' => $r->transaction_type ?? 'gold',
                'notes'            => $r->notes ?? '',
                'is_closed'        => false,
            ];
        })->all();
    }

    /**
     * جلب تسكيرات المشتريات من جدول purchase_closing
     */
    protected function fetchPurchaseClosings(
        $companyId,
        $branchId,
        $dateFrom,
        $dateTo,
        array $karatsMap,
        array $contactsMap
    ): array {
        if (!Schema::hasTable('purchase_closing')) {
            return [];
        }

        $query = DB::table('purchase_closing');

        if (!empty($companyId) && Schema::hasColumn('purchase_closing', 'company_id')) {
            $query->where('company_id', $companyId);
        }
        if (!empty($branchId) && Schema::hasColumn('purchase_closing', 'branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if (!empty($dateFrom) && Schema::hasColumn('purchase_closing', 'doc_date')) {
            $query->whereDate('doc_date', '>=', $dateFrom);
        }
        if (!empty($dateTo) && Schema::hasColumn('purchase_closing', 'doc_date')) {
            $query->whereDate('doc_date', '<=', $dateTo);
        }

        $rows = $query->orderByDesc('id')->get();

        return $rows->map(function ($r) use ($karatsMap, $contactsMap) {
            $netW     = (float) ($r->net_weight ?? 0);
            $jewelryW = (float) ($r->jewelry_weight ?? 0);
            $weight   = $netW + $jewelryW;
            $amount   = (float) ($r->total_amount ?? $r->net_amount ?? 0);
            $kId      = $r->karat_id ?? null;

            return [
                'uid'              => 'purchase-' . $r->id,
                'id'               => $r->id,
                'source_type'      => 'purchases',
                'source_label'     => 'مشتريات',
                'doc_no'           => $r->doc_no ?? (string) $r->id,
                'doc_date'         => $r->doc_date ?? $r->created_at,
                'contact_id'       => $r->contact_id ?? null,
                'contact_name'     => $contactsMap[$r->contact_id] ?? '',
                'karat_id'         => $kId,
                'karat_name'       => $karatsMap[$kId] ?? ($kId ? "عيار {$kId}" : 'غير محدد'),
                'net_weight'       => round($netW, 3),
                'jewelry_weight'   => round($jewelryW, 3),
                'weight'           => round($weight, 3),
                'gram_price'       => (float) ($r->gram_price ?? 0),
                'net_amount'       => round((float) ($r->net_amount ?? 0), 2),
                'jewelry_amount'   => round((float) ($r->jewelry_amount ?? 0), 2),
                'total_amount'     => round($amount, 2),
                'transaction_type' => $r->transaction_type ?? 'gold',
                'notes'            => $r->notes ?? '',
                'is_closed'        => false,
            ];
        })->all();
    }

    /**
     * جلب إعدادات الشركة من company_settings
     */
    protected function getCompanySettings($companyId): ?object
    {
        if (!Schema::hasTable('company_settings')) {
            return null;
        }

        $query = DB::table('company_settings');
        if (!empty($companyId)) {
            $query->where('company_id', $companyId);
        }

        return $query->orderBy('company_id', 'asc')->first();
    }

    /**
     * خريطة العيارات [id => name]
     */
    protected function getKaratsMap($companyId): array
    {
        if (!Schema::hasTable('karats')) {
            return [];
        }

        $query = DB::table('karats');
        if (!empty($companyId) && Schema::hasColumn('karats', 'company_id')) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->pluck('name', 'id')->all();
    }

    /**
     * خريطة العملاء/الموردين [id => name]
     */
    protected function getContactsMap($companyId): array
    {
        if (!Schema::hasTable('contacts')) {
            return [];
        }

        $query = DB::table('contacts');
        if (!empty($companyId) && Schema::hasColumn('contacts', 'company_id')) {
            $query->where('company_id', $companyId);
        }

        return $query->pluck('name', 'id')->all();
    }
}
