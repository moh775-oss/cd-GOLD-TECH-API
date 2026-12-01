<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bank;
use App\Models\Branch;
use App\Models\CompanySetting;
use App\Models\Contact;
use App\Models\CostCenter;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Karat;
use App\Models\Safe;
use App\Models\Store;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Http\Request;
use Throwable;

class CompanySettingController extends Controller
{
    public function show(Request $request)
    {
        $companyId = (int) $request->user()->company_id;

        try {
            $settings = CompanySetting::getCachedForCompany($companyId);

            return response()->json([
                'success' => true,
                'code' => 200,
                'message' => 'تم جلب إعدادات الشركة',
                'data' => $settings,
                'options' => $this->loadOptions($companyId),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'code' => 500,
                'message' => 'فشل جلب الإعدادات: ' . $e->getMessage(),
                'data' => null,
            ], 500);
        }
    }

    public function update(Request $request)
    {
        $companyId = (int) $request->user()->company_id;

        $validated = $request->validate([
            'default_branch_id' => ['nullable', 'integer'],
            'default_user_id' => ['nullable', 'integer'],
            'default_store_id' => ['nullable', 'integer'],
            'default_pure_store_id' => ['nullable', 'integer'],
            'default_scrap_store_id' => ['nullable', 'integer'],
            'default_worked_store_id' => ['nullable', 'integer'],
            'default_item_id' => ['nullable', 'integer'],
            'default_karat_id' => ['nullable', 'integer'],
            'default_category_id' => ['nullable', 'integer'],
            'default_safe_id' => ['nullable', 'integer'],
            'default_bank_id' => ['nullable', 'integer'],
            'default_customer_id' => ['nullable', 'integer'],
            'default_supplier_id' => ['nullable', 'integer'],
            'base_currency_id' => ['nullable', 'integer'],
            'default_tax_id' => ['nullable', 'integer'],
            'default_fiscal_year_id' => ['nullable', 'integer'],
            'default_cost_center_id' => ['nullable', 'integer'],

            'company_currency' => ['nullable', 'string', 'max:50'],
            'default_gold_type' => ['nullable', 'string', 'max:50'],
            'default_item_type' => ['nullable', 'string', 'max:50'],
            'default_category_name' => ['nullable', 'string', 'max:150'],
            'default_karat_name' => ['nullable', 'string', 'max:100'],
            'default_store_name' => ['nullable', 'string', 'max:150'],
            'default_item_name' => ['nullable', 'string', 'max:150'],
            'gold_price_source' => ['nullable', 'string', 'max:100'],

            'invoice_prefix_sale' => ['nullable', 'string', 'max:30'],
            'invoice_prefix_purchase' => ['nullable', 'string', 'max:30'],
            'voucher_prefix_receipt' => ['nullable', 'string', 'max:30'],
            'voucher_prefix_payment' => ['nullable', 'string', 'max:30'],
            'journal_prefix' => ['nullable', 'string', 'max:30'],

            'tax_enabled' => ['nullable', 'boolean'],
            'default_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'auto_assign_store_by_karat' => ['nullable', 'boolean'],
            'allow_negative_stock' => ['nullable', 'boolean'],
            'allow_negative_gold' => ['nullable', 'boolean'],
            'print_show_tax' => ['nullable', 'boolean'],
            'print_notes' => ['nullable', 'string', 'max:2000'],

            'notifications_enabled' => ['nullable', 'boolean'],
            'notification_sound_enabled' => ['nullable', 'boolean'],
            'wage_notifications_enabled' => ['nullable', 'boolean'],
            'wage_notify_after_days' => ['nullable', 'integer', 'min:0'],
            'wage_notify_after_hours' => ['nullable', 'integer', 'min:0'],
            'wage_notify_at_time' => ['nullable', 'string', 'max:20'],
            'wage_notify_rule_text' => ['nullable', 'string', 'max:1000'],
            'wage_notify_message' => ['nullable', 'string', 'max:2000'],
            'invoice_notifications_enabled' => ['nullable', 'boolean'],
            'voucher_notifications_enabled' => ['nullable', 'boolean'],
            'custom_note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $settings = CompanySetting::firstOrCreate(
                ['company_id' => $companyId],
                ['company_id' => $companyId]
            );

            $settings->update($validated);
            CompanySetting::forgetCache($companyId);
            $fresh = CompanySetting::getCachedForCompany($companyId);

            return response()->json([
                'success' => true,
                'code' => 200,
                'message' => 'تم حفظ إعدادات الشركة بنجاح',
                'data' => $fresh,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'code' => 500,
                'message' => 'فشل حفظ الإعدادات: ' . $e->getMessage(),
                'data' => null,
            ], 500);
        }
    }

    private function loadOptions(int $companyId): array
    {
        return [
            'branches' => Branch::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
            'users' => User::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
            'stores' => Store::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name', 'branch_id']),
            'items' => Item::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name', 'code']),
            'karats' => Karat::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name', 'the_value']),
            'categories' => ItemCategory::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
            'safes' => Safe::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
            'banks' => Bank::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
            'customers' => Contact::where('company_id', $companyId)->where('is_active', 1)->whereIn('contact_type', ['customer', 'both'])->orderBy('id')->get(['id', 'name']),
            'suppliers' => Contact::where('company_id', $companyId)->where('is_active', 1)->whereIn('contact_type', ['supplier', 'both'])->orderBy('id')->get(['id', 'name']),
            'currencies' => class_exists(Currency::class) ? Currency::where('company_id', $companyId)->get(['id', 'name', 'code']) : [],
            'taxes' => class_exists(Tax::class) ? Tax::where('company_id', $companyId)->get(['id', 'name', 'rate']) : [],
            'fiscal_years' => class_exists(FiscalYear::class) ? FiscalYear::where('company_id', $companyId)->orderByDesc('id')->get(['id', 'name']) : [],
            'cost_centers' => class_exists(CostCenter::class) ? CostCenter::where('company_id', $companyId)->where('is_active', 1)->get(['id', 'name']) : [],
        ];
    }
}
