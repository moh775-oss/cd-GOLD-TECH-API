<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Bank;
use App\Models\CompanyAccountMapping;
use App\Models\Contact;
use App\Models\DocumentType;
use App\Models\JournalEntry;
use App\Models\Safe;
use App\Models\SalesInvoice;
use App\Models\Store;
use App\Models\Tax;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SalesInvoiceJournalService
{
    public function __construct(private MasterService $master) {}

    /**
     * ✅ إنشاء قيد محاسبي لفاتورة مبيعات
     *    - قيد المبالغ: مدين (صندوق/بنك/عميل) — دائن (إيراد + ضريبة)
     *    - قيد الذهب: مدين (متداول 1320001) — دائن (خزينة Store.account_id)
     */
    public function create(SalesInvoice $invoice): ?JournalEntry
    {
        try {
            return DB::transaction(function () use ($invoice) {
                $lines = $this->buildLines($invoice);
                if (empty($lines)) {
                    return null;
                }

                $docType = $this->resolveDocType($invoice->gold_type);
                if (!$docType) {
                    throw new RuntimeException('نوع مستند قيد المبيعات (SALE_JOURNAL/SALE) غير موجود');
                }

                $res = $this->master->createJournalEntry([
                    'company_id'       => $invoice->company_id,
                    'branch_id'        => $invoice->branch_id,
                    'doc_no'           => $invoice->doc_no,
                    'journal_date'     => $invoice->doc_date,
                    'document_type_id' => $docType->id,
                    'document_id'      => $invoice->id,
                    'currency_id'      => $invoice->currency_id,
                    'exchange_rate'    => $invoice->exchange_rate ?? 1,
                    'transaction_type' => 'both',
                    'description'      => "فاتورة مبيعات رقم {$invoice->doc_no}",
                    'user_id'          => Auth::id(),
                ], $lines);

                if (!$res['success']) {
                    throw new RuntimeException($res['message'] ?? 'فشل إنشاء القيد');
                }

                return JournalEntry::find($res['data']['id']);
            });
        } catch (Throwable $e) {
            Log::error('SalesInvoiceJournalService@create: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * ✅ حذف قيود الفاتورة (يُستخدم عند الحذف أو التعديل)
     */
    public function delete(SalesInvoice $invoice): void
    {
        $docTypes = DocumentType::whereIn('type_code', [
            'SALE_JOURNAL', 'SALE', 'PURE_SALE', 'WORKED_SALE', 'GOLD_SALE',
        ])->pluck('id')->all();

        if (empty($docTypes)) {
            return;
        }

        DB::transaction(function () use ($invoice, $docTypes) {
            $journals = JournalEntry::where('company_id', $invoice->company_id)
                ->whereIn('document_type_id', $docTypes)
                ->where('document_id', $invoice->id)
                ->get();

            foreach ($journals as $j) {
                $j->details()->delete();
                $j->delete();
            }
        });
    }

    // ============================================================
    //                    بناء سطور القيد
    // ============================================================

    private function buildLines(SalesInvoice $invoice): array
    {
        $companyId = (int) $invoice->company_id;

        $mapping = CompanyAccountMapping::where('company_id', $companyId)->first();
        if (!$mapping) {
            throw new RuntimeException('يرجى إعداد الحسابات الوسيطة أولاً من صفحة (الحسابات الوسيطة)');
        }

        // ============ حسابات المبالغ ============
        $moneyAccount   = $this->resolveMoneyAccount($invoice, $mapping, $companyId);
        $revenueAccount = $this->resolveRevenueAccount($invoice->gold_type, $mapping, $companyId);
        $taxAccount     = $this->resolveTaxAccount($companyId, $invoice);

        // ============ حسابات الذهب ============
        $settlementAccount = $this->resolveAccount(
            $companyId,
            $mapping->sale_gold_settlement_acc_no,
            'متداول بيع وشراء ذهب'
        );
        $treasuryAccount = $this->resolveTreasuryAccount($invoice, $companyId);

        // المبالغ والأوزان
        $totalAmount      = (float) $invoice->total_amount;
        $beforeTax        = (float) $invoice->price_before_tax;
        $taxAmount        = (float) $invoice->tax_amount;
        $calibratedWeight = (float) $invoice->total_gross_weight; // معاير مسبقاً بالعيار الافتراضي
        $defaultKaratId   = $this->master->getDefaultKaratId($companyId);
        $desc             = "فاتورة مبيعات رقم {$invoice->doc_no}";
        $costCenterId     = $invoice->cost_center_id;

        $lines = [];

        // ✅ 1) مدين: الصندوق / البنك / العميل — إجمالي الفاتورة
        $lines[] = [
            'account_id'     => $moneyAccount->id,
            'cost_center_id' => $costCenterId,
            'debit_amount'   => $totalAmount,
            'credit_amount'  => 0,
            'gold_debit'     => 0,
            'gold_credit'    => 0,
            'description'    => $desc,
        ];

        // ✅ 2) دائن: إيراد المبيعات (قبل الضريبة)
        if ($beforeTax > 0) {
            $lines[] = [
                'account_id'     => $revenueAccount->id,
                'cost_center_id' => $costCenterId,
                'debit_amount'   => 0,
                'credit_amount'  => $beforeTax,
                'gold_debit'     => 0,
                'gold_credit'    => 0,
                'description'    => $desc,
            ];
        }

        // ✅ 3) دائن: ضريبة القيمة المضافة (إن وجدت)
        if ($taxAmount > 0 && $taxAccount) {
            $lines[] = [
                'account_id'     => $taxAccount->id,
                'cost_center_id' => $costCenterId,
                'debit_amount'   => 0,
                'credit_amount'  => $taxAmount,
                'gold_debit'     => 0,
                'gold_credit'    => 0,
                'description'    => $desc . ' — ضريبة القيمة المضافة',
            ];
        }

        // ✅ 4) قيد الذهب — مدين: متداول بيع وشراء ذهب (1320001)
        if ($calibratedWeight > 0 && $defaultKaratId) {
            $lines[] = [
                'account_id'     => $settlementAccount->id,
                'cost_center_id' => $costCenterId,
                'debit_amount'   => 0,
                'credit_amount'  => 0,
                'gold_debit'     => $calibratedWeight,
                'gold_credit'    => 0,
                'karat_id'       => $defaultKaratId,
                'description'    => $desc . ' — ذهب',
            ];

            // ✅ 5) دائن: خزينة الذهب (Store.account_id)
            $lines[] = [
                'account_id'     => $treasuryAccount->id,
                'cost_center_id' => $costCenterId,
                'debit_amount'   => 0,
                'credit_amount'  => 0,
                'gold_debit'     => 0,
                'gold_credit'    => $calibratedWeight,
                'karat_id'       => $defaultKaratId,
                'description'    => $desc . ' — ذهب',
            ];
        }

        return $lines;
    }

    // ============================================================
    //                    تحديد الحسابات
    // ============================================================

    /**
     * ✅ حساب المدين (المبالغ): صندوق / بنك / عميل / حساب وسيط
     */
    private function resolveMoneyAccount(SalesInvoice $invoice, CompanyAccountMapping $mapping, int $companyId): Account
    {
        $method = $invoice->payment_method;

        // 1. نقدي → صندوق (safes.acc_no)
        if ($method === 'cash' && $invoice->safe_id) {
            $safe = Safe::find($invoice->safe_id);
            if ($safe?->acc_no) {
                return $this->resolveAccount($companyId, $safe->acc_no, 'الصندوق');
            }
        }

        // 2. بنك/تحويل → بنك (banks.acc_no)
        if (in_array($method, ['bank', 'transfer'], true) && $invoice->bank_id) {
            $bank = Bank::find($invoice->bank_id);
            if ($bank?->acc_no) {
                return $this->resolveAccount($companyId, $bank->acc_no, 'البنك');
            }
        }

        // 3. آجل → عميل (contacts.acc_no)
        if ($invoice->contact_id) {
            $contact = Contact::find($invoice->contact_id);
            if ($contact?->acc_no) {
                return $this->resolveAccount($companyId, $contact->acc_no, 'العميل');
            }
        }

        // 4. fallback: حساب تسكير مبيعات المبالغ
        if (!empty($mapping->sale_cash_settlement_acc_no)) {
            return $this->resolveAccount(
                $companyId,
                $mapping->sale_cash_settlement_acc_no,
                'حساب تسكير مبيعات المبالغ'
            );
        }

        throw new RuntimeException('تعذر تحديد حساب المدين (لا صندوق/بنك/عميل/حساب وسيط)');
    }

    /**
     * ✅ حساب الإيراد حسب نوع الذهب
     *    - pure    → sale_pure_acc_no   (4110002)
     *    - worked  → sale_worked_acc_no (4110001)
     *    - gold    → sale_gold_acc_no   (4110003)
     */
    private function resolveRevenueAccount(string $goldType, CompanyAccountMapping $mapping, int $companyId): Account
    {
        // ✅ الأنواع الثلاثة + توافق مع 'scrap' القديم
        $accNo = match ($goldType) {
            'pure'          => $mapping->sale_pure_acc_no,
            'worked'        => $mapping->sale_worked_acc_no,
            'gold', 'scrap' => $mapping->sale_gold_acc_no,
            default         => null,
        };

        if (empty($accNo)) {
            $label = match ($goldType) {
                'pure'   => 'مبيعات ذهب صافي',
                'worked' => 'مبيعات ذهب مصاغ',
                'gold'   => 'مبيعات ذهب',
                default  => 'مبيعات ذهب',
            };
            throw new RuntimeException("لم يتم إعداد ({$label}) في الحسابات الوسيطة");
        }

        return $this->resolveAccount($companyId, $accNo, "حساب إيراد ({$goldType})");
    }

    /**
     * ✅ حساب الضريبة (إن وجدت)
     */
    /**
     * ✅ حساب ضريبة القيمة المضافة مبيعات (2620001) — يُجلب أو يُنشأ تلقائياً عند وجود ضريبة
     */
    private function resolveTaxAccount(int $companyId, SalesInvoice $invoice, ?CompanyAccountMapping $mapping = null): ?Account
    {
        $taxAmount = (float) $invoice->tax_amount;
        if ($taxAmount <= 0) {
            return null;
        }

        // 1. إذا كان للحساب رقم محدد في الضريبة أو الحسابات الوسيطة نستخدمه أولاً، وإلا فالحساب الافتراضي 2620001
        $accNo = '2620001';

        if ($invoice->tax_id) {
            $tax = Tax::find($invoice->tax_id);
            if ($tax && !empty($tax->acc_no)) {
                $accNo = (string) $tax->acc_no;
            }
        } elseif ($mapping) {
            foreach (['sale_tax_acc_no', 'tax_acc_no', 'vat_acc_no'] as $col) {
                if (!empty($mapping->{$col})) {
                    $accNo = (string) $mapping->{$col};
                    break;
                }
            }
        }

        $account = Account::where('company_id', $companyId)
            ->where('acc_no', $accNo)
            ->first();

        if ($account) {
            if (!(int) $account->is_active) {
                $account->update(['is_active' => 1]);
            }
            return $account;
        }

        // 2. إنشاء حساب (2620001 - ضريبة القيمة المضافة مبيعات) تلقائياً إذا لم يكن موجوداً
        $parentAccount = Account::where('company_id', $companyId)
            ->where('acc_no', '262')
            ->first();

        return Account::create([
            'company_id'     => $companyId,
            'branch_id'      => $invoice->branch_id,
            'acc_no'         => $accNo,
            'father_acc_no'  => $parentAccount?->acc_no ?? '262',
            'name'           => 'ضريبة القيمة المضافة مبيعات',
            'account_nature' => 'credit',
            'account_level'  => $parentAccount ? ((int) $parentAccount->account_level + 1) : 4,
            'account_type'   => 'system',
            'is_active'      => 1,
        ]);
    }

    /**
     * ✅ خزينة الذهب — من جدول store عبر account_id (وليس acc_no)
     */
    private function resolveTreasuryAccount(SalesInvoice $invoice, int $companyId): Account
    {
        if (!$invoice->store_id) {
            throw new RuntimeException('الفاتورة لا تحتوي على خزينة (store_id)');
        }

        $store = Store::find($invoice->store_id);
        if (!$store) {
            throw new RuntimeException('خزينة الذهب غير موجودة');
        }

        if (empty($store->account_id)) {
            throw new RuntimeException(
                "خزينة الذهب ({$store->name}) غير مرتبطة بحساب محاسبي. يرجى ربطها بحساب من صفحة الخزائن"
            );
        }

        $account = Account::where('company_id', $companyId)
            ->where('id', $store->account_id)
            ->where('is_active', 1)
            ->first();

        if (!$account) {
            throw new RuntimeException(
                "حساب خزينة الذهب ({$store->name}) غير موجود أو غير مفعل في دليل الحسابات"
            );
        }

        return $account;
    }

    /**
     * ✅ جلب حساب بواسطة acc_no (يُستخدم للصندوق/البنك/العميل/الحسابات الوسيطة)
     */
    private function resolveAccount(int $companyId, string $accNo, string $label): Account
    {
        $account = Account::where('company_id', $companyId)
            ->where('acc_no', $accNo)
            ->where('is_active', 1)
            ->first();

        if (!$account) {
            throw new RuntimeException("{$label} ({$accNo}) غير موجود أو غير مفعل في دليل الحسابات");
        }

        return $account;
    }

    /**
     * ✅ نوع مستند القيد المحاسبي
     */
    private function resolveDocType(string $goldType): ?DocumentType
    {
        $codes = match ($goldType) {
            'pure'          => ['SALE_JOURNAL', 'PURE_SALE', 'SALE'],
            'worked'        => ['SALE_JOURNAL', 'WORKED_SALE', 'SALE'],
            'gold', 'scrap' => ['SALE_JOURNAL', 'GOLD_SALE', 'WORKED_SALE', 'SALE'],
            default         => ['SALE_JOURNAL', 'SALE'],
        };

        foreach ($codes as $code) {
            $dt = DocumentType::where('type_code', $code)->first();
            if ($dt) {
                return $dt;
            }
        }

        return null;
    }
}
