<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bank;
use App\Models\CompanySetting;
use App\Models\Contact;
use App\Models\CostCenter;
use App\Models\Currency;
use App\Models\DocumentType;
use App\Models\Item;
use App\Models\Karat;
use App\Models\Safe;
use App\Models\SalesInvoice;
use App\Models\Store;
use App\Models\Tax;
use App\Services\DocumentNumberService;
use App\Services\MasterService;
use App\Services\SalesInvoiceJournalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SalesInvoiceController extends Controller
{
    public function __construct(
        private MasterService $masterService,
        private DocumentNumberService $numberService,
        private SalesInvoiceJournalService $journalService
    ) {}

    // ============================================================
    //             الصافي (pure)
    // ============================================================

    public function indexNet(Request $request)
    {
        $request->merge(['gold_type' => 'pure']);
        return $this->indexByGoldType($request, 'pure', 'تقرير مبيعات الذهب الصافي');
    }

    public function createNet(Request $request)
    {
        return $this->buildCreateResponse($request, 'pure');
    }

    public function editNet(Request $request, int $id)
    {
        return $this->buildEditResponse($request, $id, 'pure');
    }

    // ============================================================
    //             المصاغ (worked)
    // ============================================================

    public function indexJewelry(Request $request)
    {
        $request->merge(['gold_type' => 'worked']);
        return $this->indexByGoldType($request, 'worked', 'تقرير مبيعات المصاغ');
    }

    public function createJewelry(Request $request)
    {
        return $this->buildCreateResponse($request, 'worked');
    }

    public function editJewelry(Request $request, int $id)
    {
        return $this->buildEditResponse($request, $id, 'worked');
    }

    // ============================================================
    //             الذهب العادي (gold)
    // ============================================================

    public function indexGold(Request $request)
    {
        $request->merge(['gold_type' => 'gold']);
        return $this->indexByGoldType($request, 'gold', 'تقرير مبيعات الذهب');
    }

    public function createGold(Request $request)
    {
        return $this->buildCreateResponse($request, 'gold');
    }

    public function editGold(Request $request, int $id)
    {
        return $this->buildEditResponse($request, $id, 'gold');
    }

    // ============================================================
    //             عرض / طباعة
    // ============================================================

    public function show(Request $request, int $id)
    {
        $invoice = SalesInvoice::with(['contact', 'store', 'details.item', 'details.karat'])
            ->where('company_id', $request->user()->company_id)
            ->find($id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'الفاتورة غير موجودة',
                'data' => null,
                'code' => 404,
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم الجلب',
            'data' => $invoice,
            'code' => 200,
        ]);
    }

    public function print(Request $request, int $id)
    {
        $invoice = SalesInvoice::with(['contact', 'store', 'details.item', 'details.karat'])
            ->where('company_id', $request->user()->company_id)
            ->find($id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'الفاتورة غير موجودة',
                'data' => null,
                'code' => 404,
            ], 404);
        }

        $companySetting = CompanySetting::where('company_id', $request->user()->company_id)->first();

        return response()->json([
            'success' => true,
            'message' => 'بيانات طباعة الفاتورة',
            'data'    => [
                'invoice'          => $invoice,
                'company_settings' => $companySetting,
                'printed_at'       => now()->toDateTimeString(),
                'printed_by'       => $request->user()->name ?? '',
            ],
            'code' => 200,
        ]);
    }

    // ============================================================
    //             الحفظ (store) — إنشاء الفاتورة + القيد
    // ============================================================

    public function store(Request $request)
    {
        $data = $this->validatePayload($request, false);
        $companyId = (int) $request->user()->company_id;
        $branchId  = (int) $data['branch_id'];
        $userId    = (int) $request->user()->id;

        $ctx = $this->masterService->validateContext($companyId, $branchId, $userId);
        if (!$ctx['success']) {
            return response()->json($ctx, $ctx['code'] ?? 403);
        }

        try {
            $invoice = DB::transaction(function () use ($data, $companyId, $branchId, $userId) {
                $headerGoldType = $data['gold_type'] ?? 'worked';
                $docType = $this->resolveSalesDocType($headerGoldType);

                $docNo = !empty($data['doc_no'])
                    ? (int) $data['doc_no']
                    : ($docType ? $this->numberService->generate($companyId, $branchId, $docType->id) : 1);

                $prepared = $this->prepareDetailsAndTotals(
                    $data['details'],
                    $companyId,
                    $branchId,
                    $userId,
                    $headerGoldType,
                    $data
                );

                $paidAmount      = (float) ($data['paid_amount'] ?? 0);
                $totalAmount     = $prepared['totals']['total_amount'];
                $remainingAmount = round(max(0, $totalAmount - $paidAmount), 2);
                $exchangeRate    = (float) ($data['exchange_rate'] ?? 1);

                $invoice = SalesInvoice::create([
                    'company_id'            => $companyId,
                    'branch_id'             => $branchId,
                    'store_id'              => $data['store_id'] ?? null,
                    'doc_no'                => $docNo,
                    'doc_date'              => $data['doc_date'],
                    'contact_id'            => $data['contact_id'] ?? null,
                    'cost_center_id'        => $data['cost_center_id'] ?? null,
                    'safe_id'               => $data['safe_id'] ?? null,
                    'bank_id'               => $data['bank_id'] ?? null,
                    'payment_method'        => $data['payment_method'] ?? null,
                    'currency_id'           => $data['currency_id'] ?? null,
                    'exchange_rate'         => $exchangeRate,
                    'price_with_exchange'   => round($totalAmount * $exchangeRate, 2),
                    'tax_id'                => $data['tax_id'] ?? null,
                    'tax_rate'              => $data['tax_rate'] ?? 0,
                    'price_before_tax'      => $prepared['totals']['price_before_tax'],
                    'tax_amount'            => $prepared['totals']['tax_amount'],
                    'discount_amount'       => $prepared['totals']['discount_amount'],
                    'price_after_discount'  => $prepared['totals']['price_after_discount'],
                    'price_with_tax'        => $prepared['totals']['price_with_tax'],
                    'total_weight'          => $prepared['totals']['total_weight'],
                    'total_quantity'        => $prepared['totals']['total_quantity'],
                    'total_original_weight' => $prepared['totals']['total_original_weight'],
                    'total_gross_weight'    => $prepared['totals']['total_gross_weight'],
                    'total_making'          => $prepared['totals']['total_making'],
                    'total_amount'          => $totalAmount,
                    'paid_amount'           => round($paidAmount, 2),
                    'remaining_amount'      => $remainingAmount,
                    'transaction_type'      => $data['transaction_type'] ?? 'cash',
                    'gold_type'             => $headerGoldType,
                    'status'                => $data['status'] ?? 'draft',
                    'notes'                 => $data['notes'] ?? null,
                    'user_id'               => $userId,
                ]);

                $invoice->details()->createMany($prepared['details']);

                // ✅ إنشاء القيد المحاسبي تلقائياً
                $this->journalService->create($invoice);

                return $invoice->load(['contact', 'store', 'details.item', 'details.karat']);
            });

            return response()->json([
                'success' => true,
                'message' => 'تم حفظ فاتورة المبيعات بنجاح',
                'data'    => $invoice,
                'code'    => 201,
            ], 201);
        } catch (Throwable $e) {
            Log::error('SalesInvoiceController@store: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'فشل حفظ الفاتورة: ' . $e->getMessage(),
                'data'    => null,
                'code'    => 500,
            ], 500);
        }
    }

    // ============================================================
    //             التعديل (update) — حذف القيد القديم + إنشاء جديد
    // ============================================================

    public function update(Request $request, int $id)
    {
        $companyId = (int) $request->user()->company_id;
        $userId    = (int) $request->user()->id;

        $invoice = SalesInvoice::with('details')->where('company_id', $companyId)->find($id);
        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'الفاتورة غير موجودة',
                'data' => null,
                'code' => 404,
            ], 404);
        }

        if ($invoice->status === 'posted' && !$request->boolean('allow_posted_edit', false)) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن تعديل فاتورة مرحّلة مباشرة',
                'data' => null,
                'code' => 422,
            ], 422);
        }

        $data = $this->validatePayload($request, true);
        $branchId = (int) ($data['branch_id'] ?? $invoice->branch_id);

        try {
            $updated = DB::transaction(function () use ($invoice, $data, $companyId, $branchId, $userId) {
                $detailsInput   = $data['details'] ?? $invoice->details->toArray();
                $headerGoldType = $data['gold_type'] ?? $invoice->gold_type ?? 'worked';

                $prepared = $this->prepareDetailsAndTotals(
                    $detailsInput,
                    $companyId,
                    $branchId,
                    $userId,
                    $headerGoldType,
                    $data
                );

                $paidAmount      = (float) ($data['paid_amount'] ?? $invoice->paid_amount);
                $totalAmount     = $prepared['totals']['total_amount'];
                $remainingAmount = round(max(0, $totalAmount - $paidAmount), 2);
                $exchangeRate    = (float) ($data['exchange_rate'] ?? $invoice->exchange_rate);

                $invoice->update([
                    'branch_id'             => $branchId,
                    'store_id'              => array_key_exists('store_id', $data) ? $data['store_id'] : $invoice->store_id,
                    'doc_date'              => $data['doc_date'] ?? $invoice->doc_date,
                    'contact_id'            => array_key_exists('contact_id', $data) ? $data['contact_id'] : $invoice->contact_id,
                    'cost_center_id'        => array_key_exists('cost_center_id', $data) ? $data['cost_center_id'] : $invoice->cost_center_id,
                    'safe_id'               => array_key_exists('safe_id', $data) ? $data['safe_id'] : $invoice->safe_id,
                    'bank_id'               => array_key_exists('bank_id', $data) ? $data['bank_id'] : $invoice->bank_id,
                    'payment_method'        => $data['payment_method'] ?? $invoice->payment_method,
                    'currency_id'           => array_key_exists('currency_id', $data) ? $data['currency_id'] : $invoice->currency_id,
                    'exchange_rate'         => $exchangeRate,
                    'price_with_exchange'   => round($totalAmount * $exchangeRate, 2),
                    'tax_id'                => array_key_exists('tax_id', $data) ? $data['tax_id'] : $invoice->tax_id,
                    'tax_rate'              => $data['tax_rate'] ?? $invoice->tax_rate,
                    'price_before_tax'      => $prepared['totals']['price_before_tax'],
                    'tax_amount'            => $prepared['totals']['tax_amount'],
                    'discount_amount'       => $prepared['totals']['discount_amount'],
                    'price_after_discount'  => $prepared['totals']['price_after_discount'],
                    'price_with_tax'        => $prepared['totals']['price_with_tax'],
                    'total_weight'          => $prepared['totals']['total_weight'],
                    'total_quantity'        => $prepared['totals']['total_quantity'],
                    'total_original_weight' => $prepared['totals']['total_original_weight'],
                    'total_gross_weight'    => $prepared['totals']['total_gross_weight'],
                    'total_making'          => $prepared['totals']['total_making'],
                    'total_amount'          => $totalAmount,
                    'paid_amount'           => round($paidAmount, 2),
                    'remaining_amount'      => $remainingAmount,
                    'transaction_type'      => $data['transaction_type'] ?? $invoice->transaction_type,
                    'gold_type'             => $headerGoldType,
                    'status'                => $data['status'] ?? $invoice->status,
                    'notes'                 => array_key_exists('notes', $data) ? $data['notes'] : $invoice->notes,
                ]);

                if (isset($data['details'])) {
                    $invoice->details()->delete();
                    $invoice->details()->createMany($prepared['details']);
                }

                // ✅ حذف القيد القديم + إنشاء قيد جديد
                $this->journalService->delete($invoice);
                $this->journalService->create($invoice);

                return $invoice->load(['contact', 'store', 'details.item', 'details.karat']);
            });

            return response()->json([
                'success' => true,
                'message' => 'تم تحديث الفاتورة بنجاح',
                'data'    => $updated,
                'code'    => 200,
            ]);
        } catch (Throwable $e) {
            Log::error('SalesInvoiceController@update: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'فشل تحديث الفاتورة: ' . $e->getMessage(),
                'data'    => null,
                'code'    => 500,
            ], 500);
        }
    }

    // ============================================================
    //             الحذف (destroy) — حذف القيد + الفاتورة
    // ============================================================

    public function destroy(Request $request, int $id)
    {
        $companyId = (int) $request->user()->company_id;
        $invoice = SalesInvoice::with('details')->where('company_id', $companyId)->find($id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'الفاتورة غير موجودة',
                'data' => null,
                'code' => 404,
            ], 404);
        }

        if ($invoice->status === 'posted') {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف فاتورة مرحّلة',
                'data' => null,
                'code' => 422,
            ], 422);
        }

        try {
            DB::transaction(function () use ($invoice) {
                $this->journalService->delete($invoice);
                $invoice->details()->delete();
                $invoice->delete();
            });

            return response()->json([
                'success' => true,
                'message' => 'تم حذف الفاتورة بنجاح',
                'data' => null,
                'code' => 200,
            ]);
        } catch (Throwable $e) {
            Log::error('SalesInvoiceController@destroy: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'فشل حذف الفاتورة: ' . $e->getMessage(),
                'data' => null,
                'code' => 500,
            ], 500);
        }
    }

    // ============================================================
    //             دوال مساعدة داخلية
    // ============================================================

    private function indexByGoldType(Request $request, string $goldType, string $title)
    {
        $companyId = $request->user()->company_id;

        $q = SalesInvoice::with(['contact', 'store', 'details.item', 'details.karat'])
            ->where('company_id', $companyId)
            ->where('gold_type', $goldType);

        $this->applyFilters($q, $request);

        $invoices = $q->orderByDesc('doc_date')->orderByDesc('id')->get();

        return response()->json([
            'success' => true,
            'message' => $title,
            'data'    => $invoices,
            'summary' => $this->buildSummary($invoices),
            'code'    => 200,
        ]);
    }

    private function buildCreateResponse(Request $request, string $goldType)
    {
        $companyId = $request->user()->company_id;
        $branchId  = (int) ($request->branch_id ?? $request->user()->branch_id ?? 0);

        $docType = $this->resolveSalesDocType($goldType);
        $nextDocNo = ($branchId && $docType)
            ? $this->numberService->generate($companyId, $branchId, $docType->id)
            : null;

        $karats = Karat::where('company_id', $companyId)
            ->where('is_active', 1)
            ->orderByDesc('the_value')
            ->get(['id', 'name', 'the_value']);

        $itemsQuery = Item::with('karat')
            ->where('company_id', $companyId)
            ->where('is_active', 1);

        // ✅ فلترة الأصناف حسب النوع (يدعم gold_type و item_type)
        if ($goldType === 'pure') {
            $itemsQuery->where(function ($q) {
                $q->where('gold_type', 'pure')
                  ->orWhere('item_type', 'pure');
            });
        } elseif (in_array($goldType, ['gold', 'scrap'], true)) {
            $itemsQuery->where(function ($q) {
                $q->whereIn('gold_type', ['gold', 'scrap'])
                  ->orWhereIn('item_type', ['gold', 'scrap']);
            });
        } elseif ($goldType === 'worked') {
            $itemsQuery->where(function ($q) {
                $q->where('gold_type', 'worked')
                  ->orWhere('item_type', 'worked')
                  ->orWhereNull('gold_type');
            });
        }

        $cols = [
            'id', 'code', 'name', 'item_type', 'gold_type', 'karat_id',
            'weight', 'stone_weight', 'sale_price', 'making_charge_sale',
        ];

        $items = (clone $itemsQuery)->orderBy('id')->get($cols);

        // في حال عدم وجود أصناف مطابقة للنوع المحدد، اجلب الأصناف النشطة للشركة
        if ($items->isEmpty()) {
            $items = Item::with('karat')
                ->where('company_id', $companyId)
                ->where('is_active', 1)
                ->orderBy('id')
                ->get($cols);
        }

        $message = match ($goldType) {
            'pure'   => 'بيانات نموذج مبيعات الصافي',
            'gold'   => 'بيانات نموذج مبيعات الذهب',
            'scrap'  => 'بيانات نموذج مبيعات الذهب',
            default  => 'بيانات نموذج مبيعات المصاغ',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => [
                'gold_type'    => $goldType,
                'next_doc_no'  => $nextDocNo,
                'contacts'     => Contact::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name', 'phone']),
                'stores'       => Store::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
                'safes'        => Safe::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
                'banks'        => Bank::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
                'cost_centers' => CostCenter::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
                'karats'       => $karats,
                'taxes'        => Tax::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name', 'rate']),
                'currencies'   => Currency::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'code', 'name', 'symbol']),
                'items'        => $items,
            ],
            'code' => 200,
        ]);
    }

    private function buildEditResponse(Request $request, int $id, string $goldType)
    {
        $companyId = $request->user()->company_id;
        $invoice = SalesInvoice::with('details')->where('company_id', $companyId)->find($id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'الفاتورة غير موجودة',
                'data' => null,
                'code' => 404,
            ], 404);
        }

        $formData = $this->buildCreateResponse($request, $goldType)->getData(true)['data'] ?? [];
        $formData['invoice'] = $invoice;

        return response()->json([
            'success' => true,
            'message' => 'بيانات تعديل الفاتورة',
            'data'    => $formData,
            'code'    => 200,
        ]);
    }

    private function applyFilters($query, Request $request): void
    {
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->filled('store_id')) {
            $query->where('store_id', $request->store_id);
        }
        if ($request->filled('contact_id')) {
            $query->where('contact_id', $request->contact_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('from_date')) {
            $query->whereDate('doc_date', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('doc_date', '<=', $request->to_date);
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($w) use ($s) {
                $w->where('doc_no', 'LIKE', "%{$s}%")
                    ->orWhere('notes', 'LIKE', "%{$s}%")
                    ->orWhereHas('contact', fn($c) => $c->where('name', 'LIKE', "%{$s}%"));
            });
        }
    }

    private function validatePayload(Request $request, bool $isUpdate): array
    {
        $reqRule = $isUpdate ? 'sometimes' : 'required';

        return $request->validate([
            'branch_id'         => "{$reqRule}|integer",
            'store_id'          => 'nullable|integer',
            'doc_no'            => 'nullable|integer',
            'doc_date'          => "{$reqRule}|date",
            'contact_id'        => 'nullable|integer',
            'cost_center_id'    => 'nullable|integer',
            'safe_id'           => 'nullable|integer',
            'bank_id'           => 'nullable|integer',
            'payment_method'    => 'nullable|string|max:30',
            'currency_id'       => 'nullable|integer',
            'exchange_rate'     => 'nullable|numeric|min:0.000001',
            'tax_id'            => 'nullable|integer',
            'tax_rate'          => 'nullable|numeric|min:0',
            'paid_amount'       => 'nullable|numeric|min:0',
            'transaction_type'  => 'nullable|string|max:20',
            'gold_type'         => 'nullable|string|in:pure,worked,gold,scrap',
            'status'            => 'nullable|string|in:draft,posted,cancelled',
            'notes'             => 'nullable|string|max:500',

            'details'                    => "{$reqRule}|array|min:1",
            'details.*.store_id'         => 'nullable|integer',
            'details.*.item_id'          => 'nullable|integer',
            'details.*.karat_id'         => 'nullable|integer',
            'details.*.gold_type'        => 'nullable|string|in:pure,worked,gold,scrap',
            'details.*.description'      => 'nullable|string|max:300',
            'details.*.weight'           => 'nullable|numeric|min:0',
            'details.*.original_weight'  => 'nullable|numeric|min:0',
            'details.*.stone_weight'     => 'nullable|numeric|min:0',
            'details.*.net_weight'       => 'nullable|numeric|min:0',
            'details.*.gross_weight'     => 'nullable|numeric|min:0',
            'details.*.gram_price'       => 'nullable|numeric|min:0',
            'details.*.making_charge'    => 'nullable|numeric|min:0',
            'details.*.quantity'         => 'nullable|numeric|min:0.001',
            'details.*.tax_id'           => 'nullable|integer',
            'details.*.tax_rate'         => 'nullable|numeric|min:0',
            'details.*.discount_amount'  => 'nullable|numeric|min:0',
            'details.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'details.*.currency_id'      => 'nullable|integer',
            'details.*.exchange_rate'    => 'nullable|numeric|min:0.000001',
        ]);
    }

    private function prepareDetailsAndTotals(
        array $rawDetails,
        int $companyId,
        int $branchId,
        int $userId,
        string $headerGoldType,
        array $headerData
    ): array {
        $rows = [];
        $totals = [
            'price_before_tax'      => 0.0,
            'tax_amount'            => 0.0,
            'discount_amount'       => 0.0,
            'price_after_discount'  => 0.0,
            'price_with_tax'        => 0.0,
            'total_weight'          => 0.0,
            'total_quantity'        => 0.0,
            'total_original_weight' => 0.0,
            'total_gross_weight'    => 0.0,
            'total_making'          => 0.0,
            'total_amount'          => 0.0,
        ];

        foreach ($rawDetails as $line) {
            $lineGoldType   = $line['gold_type'] ?? $headerGoldType;
            $qty            = (float) ($line['quantity'] ?? 1);
            $stoneWeight    = $lineGoldType === 'pure' ? 0.0 : (float) ($line['stone_weight'] ?? 0);
            $originalWeight = (float) ($line['original_weight'] ?? ($line['weight'] ?? 0));

            $netWeight = $lineGoldType === 'pure'
                ? $originalWeight
                : (isset($line['net_weight']) && (float) $line['net_weight'] > 0
                    ? (float) $line['net_weight']
                    : round(max(0, $originalWeight - $stoneWeight), 3));

            $weight = $netWeight;

            $grossWeight = isset($line['gross_weight']) && (float) $line['gross_weight'] > 0
                ? round((float) $line['gross_weight'], 3)
                : (!empty($line['karat_id'])
                    ? $this->masterService->calibrateGoldWeight($companyId, (int) $line['karat_id'], $netWeight)
                    : round($netWeight, 3));

            $gramPrice    = (float) ($line['gram_price'] ?? 0);
            $makingCharge = $lineGoldType === 'pure' ? 0.0 : (float) ($line['making_charge'] ?? 0);

            $lineMakingTot  = round($netWeight * $makingCharge, 2);
            $priceBeforeTax = round(($netWeight * $gramPrice) + $lineMakingTot, 2);

            $discPercent = (float) ($line['discount_percent'] ?? 0);
            $discAmount  = isset($line['discount_amount']) && (float) $line['discount_amount'] > 0
                ? round((float) $line['discount_amount'], 2)
                : round($priceBeforeTax * ($discPercent / 100), 2);

            $priceAfterDisc = round(max(0, $priceBeforeTax - $discAmount), 2);
            $taxRate        = (float) ($line['tax_rate'] ?? ($headerData['tax_rate'] ?? 0));
            $taxAmount      = round($priceAfterDisc * ($taxRate / 100), 2);
            $priceWithTax   = round($priceAfterDisc + $taxAmount, 2);

            $lineExRate  = (float) ($line['exchange_rate'] ?? ($headerData['exchange_rate'] ?? 1));
            $priceWithEx = round($priceWithTax * $lineExRate, 2);

            $rows[] = [
                'company_id'           => $companyId,
                'branch_id'            => $branchId,
                'store_id'             => $line['store_id'] ?? ($headerData['store_id'] ?? null),
                'item_id'              => $line['item_id'] ?? null,
                'karat_id'             => $line['karat_id'] ?? null,
                'gold_type'            => $lineGoldType,
                'description'          => $line['description'] ?? null,
                'weight'               => round($weight, 3),
                'original_weight'      => round($originalWeight, 3),
                'stone_weight'         => round($stoneWeight, 3),
                'net_weight'           => round($netWeight, 3),
                'gross_weight'         => round($grossWeight, 3),
                'gram_price'           => round($gramPrice, 4),
                'making_charge'        => round($makingCharge, 4),
                'quantity'             => round($qty, 3),
                'tax_id'               => $line['tax_id'] ?? ($headerData['tax_id'] ?? null),
                'tax_rate'             => round($taxRate, 4),
                'price_before_tax'     => $priceBeforeTax,
                'tax_amount'           => $taxAmount,
                'discount_amount'      => $discAmount,
                'discount_percent'     => round($discPercent, 4),
                'price_after_discount' => $priceAfterDisc,
                'price_with_tax'       => $priceWithTax,
                'currency_id'          => $line['currency_id'] ?? ($headerData['currency_id'] ?? null),
                'exchange_rate'        => $lineExRate,
                'price_with_exchange'  => $priceWithEx,
                'net_amount'           => $priceWithTax,
                'user_id'              => $userId,
            ];

            $totals['price_before_tax']      += $priceBeforeTax;
            $totals['tax_amount']            += $taxAmount;
            $totals['discount_amount']       += $discAmount;
            $totals['price_after_discount']  += $priceAfterDisc;
            $totals['price_with_tax']        += $priceWithTax;
            $totals['total_weight']          += $weight;
            $totals['total_quantity']        += $qty;
            $totals['total_original_weight'] += $originalWeight;
            $totals['total_gross_weight']    += $grossWeight;
            $totals['total_making']          += $lineMakingTot;
            $totals['total_amount']          += $priceWithTax;
        }

        foreach ($totals as $k => $v) {
            $totals[$k] = str_contains($k, 'weight') || str_contains($k, 'quantity')
                ? round($v, 3)
                : round($v, 2);
        }

        return ['details' => $rows, 'totals' => $totals];
    }

    /**
     * ✅ نوع مستند الفاتورة حسب النوع (pure / worked / gold)
     */
    private function resolveSalesDocType(string $goldType): ?DocumentType
    {
        if ($goldType === 'pure') {
            return DocumentType::where('type_code', 'PURE_SALE')->first()
                ?? DocumentType::where('type_code', 'SALE')->first();
        }
        if (in_array($goldType, ['gold', 'scrap'], true)) {
            return DocumentType::where('type_code', 'GOLD_SALE')->first()
                ?? DocumentType::where('type_code', 'WORKED_SALE')->first()
                ?? DocumentType::where('type_code', 'SALE')->first();
        }
        return DocumentType::where('type_code', 'WORKED_SALE')->first()
            ?? DocumentType::where('type_code', 'SALE')->first();
    }

    private function buildSummary($invoices): array
    {
        return [
            'count'                 => $invoices->count(),
            'total_weight'          => round($invoices->sum('total_weight'), 3),
            'total_quantity'        => round($invoices->sum('total_quantity'), 3),
            'total_original_weight' => round($invoices->sum('total_original_weight'), 3),
            'total_gross_weight'    => round($invoices->sum('total_gross_weight'), 3),
            'total_making'          => round($invoices->sum('total_making'), 2),
            'total_discount'        => round($invoices->sum('discount_amount'), 2),
            'total_tax'             => round($invoices->sum('tax_amount'), 2),
            'total_amount'          => round($invoices->sum('total_amount'), 2),
            'total_paid'            => round($invoices->sum('paid_amount'), 2),
            'total_remaining'       => round($invoices->sum('remaining_amount'), 2),
        ];
    }
}
