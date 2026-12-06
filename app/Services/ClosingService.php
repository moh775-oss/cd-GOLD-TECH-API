<?php

namespace App\Services;

use App\Models\Account;
use App\Models\CompanyAccountMapping;
use App\Models\DocumentType;
use App\Models\JournalEntry;
use App\Models\Karat;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ClosingService
{
    public function __construct(private MasterService $master) {}

    public function docTypeId(string $code, int $companyId): ?int
    {
        return DocumentType::where('type_code', $code)->value('id');
    }

    public function resolveFallbackKaratId(int $companyId, $candidate = null): int
    {
        if (!empty($candidate)) return (int)$candidate;

        $karatId = Karat::where('company_id', $companyId)
            ->where('is_active', 1)
            ->orderBy('id', 'asc')
            ->value('id');

        if ($karatId) return (int)$karatId;

        return (int)(Karat::orderBy('id', 'asc')->value('id') ?? 1);
    }

    /**
     * ✅ قراءة أرقام الحسابات الوسيطة من الجدول حسب نوع التسكير
     *    - sales:    sale_gold_settlement_acc_no + sale_cash_settlement_acc_no
     *    - purchase: purchase_gold_settlement_acc_no + purchase_cash_settlement_acc_no
     */
    private function getSettlementAccNos(int $companyId, string $kind): array
    {
        $mapping = CompanyAccountMapping::where('company_id', $companyId)->first();

        if (!$mapping) {
            throw new RuntimeException(
                'لم يتم إعداد الحسابات الوسيطة لهذه الشركة. يرجى إعدادها من صفحة (الحسابات الوسيطة) قبل تنفيذ التسكير'
            );
        }

        $isSales = $kind === 'sales';

        $goldAccNo = $isSales
            ? $mapping->sale_gold_settlement_acc_no
            : $mapping->purchase_gold_settlement_acc_no;

        $cashAccNo = $isSales
            ? $mapping->sale_cash_settlement_acc_no
            : $mapping->purchase_cash_settlement_acc_no;

        if (empty(trim((string)$goldAccNo))) {
            throw new RuntimeException(
                $isSales
                    ? 'لم يتم تحديد (حساب تسكير مبيعات ذهب) في الحسابات الوسيطة'
                    : 'لم يتم تحديد (حساب تسكير مشتريات ذهب) في الحسابات الوسيطة'
            );
        }

        if (empty(trim((string)$cashAccNo))) {
            throw new RuntimeException(
                $isSales
                    ? 'لم يتم تحديد (حساب تسكير مبيعات مبالغ) في الحسابات الوسيطة'
                    : 'لم يتم تحديد (حساب تسكير مشتريات مبالغ) في الحسابات الوسيطة'
            );
        }

        return [
            'gold' => trim((string)$goldAccNo),
            'cash' => trim((string)$cashAccNo),
        ];
    }

    public function normalizeClosingPayload(array $data, int $companyId): array
    {
        $type = $data['transaction_type'] ?? 'both';
        $hasGold = in_array($type, ['gold', 'both'], true);
        $hasCash = in_array($type, ['cash', 'both'], true);

        if ($hasGold) {
            $netWeight = round((float)($data['net_weight'] ?? 0), 3);
            $data['net_weight']     = $netWeight;
            $data['jewelry_weight'] = round((float)($data['jewelry_weight'] ?? 0), 3);
            $data['karat_id']       = $this->resolveFallbackKaratId($companyId, $data['karat_id'] ?? null);
            $data['gram_price']     = round((float)($data['gram_price'] ?? 0), 2);
            $data['net_amount']     = round($netWeight * $data['gram_price'], 2);
            $data['jewelry_amount'] = round((float)($data['jewelry_amount'] ?? 0), 2);
        } else {
            $data['net_weight']     = 0;
            $data['jewelry_weight'] = 0;
            $data['karat_id']       = $this->resolveFallbackKaratId($companyId, $data['karat_id'] ?? null);
            $data['gram_price']     = 0;
            $data['net_amount']     = 0;
            $data['jewelry_amount'] = 0;
        }

        $cashPart = $hasCash ? round((float)($data['total_amount'] ?? 0), 2) : 0;
        $goldPart = $hasGold ? round(($data['net_amount'] ?? 0) + ($data['jewelry_amount'] ?? 0), 2) : 0;

        if ($type === 'both' || $hasCash) {
            $data['total_amount'] = $cashPart;
        } else {
            $data['total_amount'] = $goldPart;
        }

        return $data;
    }

    /**
     * ✅ بدون تحويل — نُمرّر العيار الأصلي والوزن الأصلي
     *    التحويل يتم في MasterService::mapLinesToDetails
     */
    public function buildLines(string $kind, array $data, int $companyId): array
    {
        $contactAccNo = trim((string)($data['contact_acc_no'] ?? ''));
        if ($contactAccNo === '') {
            throw new RuntimeException('رقم حساب العميل/المورد غير متوفر');
        }

        $partyAccount = Account::where('company_id', $companyId)
            ->where('acc_no', $contactAccNo)
            ->where('is_active', 1)
            ->first();
        if (!$partyAccount) {
            throw new RuntimeException("حساب الطرف المقابل ({$contactAccNo}) غير موجود أو غير مفعل");
        }

        // ✅ قراءة أرقام الحسابات الوسيطة من الجدول
        $accNos = $this->getSettlementAccNos($companyId, $kind);

        $goldAccount = Account::where('company_id', $companyId)
            ->where('acc_no', $accNos['gold'])
            ->where('is_active', 1)
            ->first();

        $cashAccount = Account::where('company_id', $companyId)
            ->where('acc_no', $accNos['cash'])
            ->where('is_active', 1)
            ->first();

        $txType       = $data['transaction_type'] ?? 'both';
        $desc         = $data['notes'] ?? ($kind === 'sales' ? 'تسكير مبيعات' : 'تسكير مشتريات');
        $karatId      = $data['karat_id'] ?? null;
        $costCenterId = $data['cost_center_id'] ?? null;

        $hasGold = in_array($txType, ['gold', 'both'], true);
        $hasCash = in_array($txType, ['cash', 'both'], true);

        $weight = 0.0;
        $goldValue = 0.0;

        if ($hasGold) {
            if (!$goldAccount) {
                throw new RuntimeException(
                    "حساب تسكير " . ($kind === 'sales' ? 'مبيعات' : 'مشتريات') .
                    " ذهب ({$accNos['gold']}) غير موجود أو غير مفعل في دليل الحسابات"
                );
            }

            $weight = round((float)($data['net_weight'] ?? 0), 3);
            if ($weight <= 0) {
                throw new RuntimeException('الوزن المعاير يجب أن يكون أكبر من صفر');
            }

            // ✅ لا تحويل — نُمرّر الوزن الأصلي والعيار الأصلي
            //    MasterService::mapLinesToDetails يقوم بالتحويل

            $netAmount  = round((float)($data['net_amount'] ?? 0), 2);
            $jewelryAmt = round((float)($data['jewelry_amount'] ?? 0), 2);
            $gramPrice  = round((float)($data['gram_price'] ?? 0), 2);
            $goldValue  = round($netAmount + $jewelryAmt, 2);

            if ($goldValue <= 0 && $gramPrice > 0) {
                $goldValue = round($weight * $gramPrice, 2);
            }
        }

        $cashAmount = 0.0;
        if ($hasCash) {
            $cashAmount = round((float)($data['total_amount'] ?? 0), 2);
            if ($txType === 'cash' && $cashAmount <= 0) {
                throw new RuntimeException('المبلغ يجب أن يكون أكبر من صفر');
            }
        }

        $totalMoneyForCounter = round($goldValue + $cashAmount, 2);

        if ($weight <= 0 && $totalMoneyForCounter <= 0) {
            throw new RuntimeException('يجب إدخال وزن ذهب أو مبلغ لتنفيذ التسكير');
        }
        if ($totalMoneyForCounter > 0 && !$cashAccount) {
            throw new RuntimeException(
                "حساب تسكير " . ($kind === 'sales' ? 'مبيعات' : 'مشتريات') .
                " مبالغ ({$accNos['cash']}) غير موجود أو غير مفعل في دليل الحسابات"
            );
        }

        $lines = [];

        if ($kind === 'sales') {
            $lines[] = [
                'account_id'     => $partyAccount->id,
                'cost_center_id' => $costCenterId,
                'debit_amount'   => $totalMoneyForCounter,
                'credit_amount'  => 0.0,
                'gold_debit'     => 0.0,
                'gold_credit'    => $weight,
                'karat_id'       => $weight > 0 ? $karatId : null,
                'description'    => $desc,
            ];

            if ($weight > 0) {
                $lines[] = [
                    'account_id'     => $goldAccount->id,
                    'cost_center_id' => $costCenterId,
                    'debit_amount'   => 0.0,
                    'credit_amount'  => 0.0,
                    'gold_debit'     => $weight,
                    'gold_credit'    => 0.0,
                    'karat_id'       => $karatId,
                    'description'    => $desc,
                ];
            }

            if ($totalMoneyForCounter > 0) {
                $lines[] = [
                    'account_id'     => $cashAccount->id,
                    'cost_center_id' => $costCenterId,
                    'debit_amount'   => 0.0,
                    'credit_amount'  => $totalMoneyForCounter,
                    'gold_debit'     => 0.0,
                    'gold_credit'    => 0.0,
                    'karat_id'       => null,
                    'description'    => $desc,
                ];
            }
        } else {
            $lines[] = [
                'account_id'     => $partyAccount->id,
                'cost_center_id' => $costCenterId,
                'debit_amount'   => 0.0,
                'credit_amount'  => $totalMoneyForCounter,
                'gold_debit'     => $weight,
                'gold_credit'    => 0.0,
                'karat_id'       => $weight > 0 ? $karatId : null,
                'description'    => $desc,
            ];

            if ($weight > 0) {
                $lines[] = [
                    'account_id'     => $goldAccount->id,
                    'cost_center_id' => $costCenterId,
                    'debit_amount'   => 0.0,
                    'credit_amount'  => 0.0,
                    'gold_debit'     => 0.0,
                    'gold_credit'    => $weight,
                    'karat_id'       => $karatId,
                    'description'    => $desc,
                ];
            }

            if ($totalMoneyForCounter > 0) {
                $lines[] = [
                    'account_id'     => $cashAccount->id,
                    'cost_center_id' => $costCenterId,
                    'debit_amount'   => $totalMoneyForCounter,
                    'credit_amount'  => 0.0,
                    'gold_debit'     => 0.0,
                    'gold_credit'    => 0.0,
                    'karat_id'       => null,
                    'description'    => $desc,
                ];
            }
        }

        return $lines;
    }

    public function createLinkedJournal(
        string $kind,
        int $companyId,
        int $branchId,
        int $docId,
        int $docTypeId,
        int $docNo,
        array $data,
        string $contactAccNo
    ): JournalEntry {
        $lines = $this->buildLines($kind, array_merge($data, [
            'contact_acc_no' => $contactAccNo,
        ]), $companyId);

        $res = $this->master->createJournalEntry([
            'company_id'       => $companyId,
            'branch_id'        => $branchId,
            'doc_no'           => $docNo,
            'journal_date'     => $data['doc_date'] ?? now()->toDateString(),
            'document_type_id' => $docTypeId,
            'document_id'      => $docId,
            'currency_id'      => $data['currency_id'] ?? null,
            'exchange_rate'    => $data['exchange_rate'] ?? 1,
            'transaction_type' => $data['transaction_type'] ?? 'both',
            'description'      => $data['notes'] ?? ($kind === 'sales' ? "تسكير مبيعات رقم {$docNo}" : "تسكير مشتريات رقم {$docNo}"),
            'user_id'          => $data['user_id'] ?? Auth::id(),
        ], $lines);

        if (!$res['success']) {
            throw new RuntimeException($res['message'] ?? 'فشل إنشاء القيد المحاسبي');
        }

        return JournalEntry::where('company_id', $companyId)->findOrFail($res['data']['id']);
    }
}
