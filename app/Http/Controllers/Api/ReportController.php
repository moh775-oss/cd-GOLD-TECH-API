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

            $settings = $this->getCompanySettings($companyId);
            $karatsMap = $this->getKaratsMap($companyId);
            $contactsMap = $this->getContactsMap($companyId);

            $salesRows = ($mode === 'all' || $mode === 'sales')
                ? $this->fetchSalesClosings($companyId, $branchId, $dateFrom, $dateTo, $karatsMap, $contactsMap)
                : [];

            $purchaseRows = ($mode === 'all' || $mode === 'purchases')
                ? $this->fetchPurchaseClosings($companyId, $branchId, $dateFrom, $dateTo, $karatsMap, $contactsMap)
                : [];

            $merged = array_merge($salesRows, $purchaseRows);

            $afterDays  = (int) ($settings->wage_notify_after_days ?? 0);
            $afterHours = (int) ($settings->wage_notify_after_hours ?? 0);
            $thresholdHours = ($afterDays * 24) + $afterHours;
            $now = Carbon::now();

            $requiredWeight = 0.0;
            $coveredWeight  = 0.0;
            $totalAmountSum = 0.0;
            $overdueCount   = 0;
            $byKarat        = [];

            foreach ($merged as $row) {
                $weight   = (float) $row['weight'];
                $amount   = (float) $row['total_amount'];
                $isClosed = (bool) $row['is_closed'];

                $totalAmountSum += $amount;
                if ($isClosed) {
                    $coveredWeight += $weight;
                } else {
                    $requiredWeight += $weight;
                }

                $ageHours = !empty($row['doc_date'])
                    ? Carbon::parse($row['doc_date'])->diffInHours($now, false)
                    : 0;

                $isOverdue = (!$isClosed && $thresholdHours > 0 && $ageHours >= max(0, $ageHours) && $ageHours >= $thresholdHours);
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
                        'total_weight'    => 0.0,
                        'total_amount'    => 0.0,
                        'count'           => 0,
                        'latest_date'     => $row['doc_date'],
                        'contact_name'    => $row['contact_name'],
                        'gram_price'      => $row['gram_price'],
                    ];
                }

                $byKarat[$kId]['total_weight'] += $weight;
                $byKarat[$kId]['total_amount'] += $amount;
                $byKarat[$kId]['count']++;

                if (!$isClosed) {
                    $byKarat[$kId]['required_weight'] += $weight;
                } else {
                    $byKarat[$kId]['covered_weight'] += $weight;
                }

                if (!empty($row['doc_date']) && (empty($byKarat[$kId]['latest_date']) || $row['doc_date'] > $byKarat[$kId]['latest_date'])) {
                    $byKarat[$kId]['latest_date']  = $row['doc_date'];
                    $byKarat[$kId]['contact_name'] = $row['contact_name'];
                    $byKarat[$kId]['gram_price']   = $row['gram_price'];
                }
            }

            $karatList = array_values($byKarat);
            usort($karatList, function ($a, $b) {
                if ($b['required_weight'] !== $a['required_weight']) {
                    return $b['required_weight'] <=> $a['required_weight'];
                }
                return $b['total_weight'] <=> $a['total_weight'];
            });

            $salesWeightSum = array_reduce($salesRows, fn($carry, $r) => $carry + (float) $r['weight'], 0.0);
            $purchaseWeightSum = array_reduce($purchaseRows, fn($carry, $r) => $carry + (float) $r['weight'], 0.0);

            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => [
                        'required_weight'  => round($requiredWeight, 3),
                        'covered_weight'   => round($coveredWeight, 3),
                        'remaining_weight' => round(max($requiredWeight, 0), 3),
                        'total_amount'     => round($totalAmountSum, 2),
                        'operations_count' => count($merged),
                        'overdue_count'    => $overdueCount,
                        'sales_weight'     => round($salesWeightSum, 3),
                        'purchase_weight'  => round($purchaseWeightSum, 3),
                    ],
                    'by_karat'   => $karatList,
                    'operations' => $merged,
                    'settings'   => [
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

    // =========================================================================
    // أضف دوالك الإضافية في ReportController هنا بنفس الأسلوب
    // =========================================================================
}