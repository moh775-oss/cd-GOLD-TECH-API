<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CompanyAccountMapping;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class CompanyAccountMappingController extends Controller
{
    /**
     * الحقول الـ 16 (كلها أرقام حسابات acc_no)
     */
    private const FIELDS = [
        'sale_cash_settlement_acc_no',
        'sale_gold_settlement_acc_no',
        'sale_pure_acc_no',
        'sale_worked_acc_no',
        'sale_gold_acc_no',
        'sale_return_pure_acc_no',
        'sale_return_worked_acc_no',
        'sale_return_gold_acc_no',
        'purchase_cash_settlement_acc_no',
        'purchase_gold_settlement_acc_no',
        'purchase_pure_acc_no',
        'purchase_worked_acc_no',
        'purchase_gold_acc_no',
        'purchase_return_pure_acc_no',
        'purchase_return_worked_acc_no',
        'purchase_return_gold_acc_no',
    ];

    public function show(Request $request)
    {
        $companyId = (int) $request->user()->company_id;

        $mapping = CompanyAccountMapping::where('company_id', $companyId)->first();

        // ✅ الحسابات تُجلب بالعمود الصحيح acc_no (بدل code)
        $accounts = Account::where('company_id', $companyId)
            ->where('is_active', 1)
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'account_type']);

        return response()->json([
            'success' => true,
            'message' => 'بيانات الحسابات الوسيطة',
            'data'    => [
                'mapping'  => $mapping,
                'accounts' => $accounts,
            ],
            'code' => 200,
        ]);
    }

    public function update(Request $request)
    {
        $companyId = (int) $request->user()->company_id;
        $userId    = (int) $request->user()->id;

        // ✅ كل الحقول إجبارية + لازم acc_no موجود في حسابات الشركة
        $rules = [];
        foreach (self::FIELDS as $f) {
            $rules[$f] = [
                'required',
                'string',
                function ($attr, $value, $fail) use ($companyId) {
                    $exists = Account::where('company_id', $companyId)
                        ->where('acc_no', $value)
                        ->exists();
                    if (!$exists) {
                        $fail('رقم الحساب غير صحيح أو لا ينتمي لهذه الشركة');
                    }
                },
            ];
        }

        $data = $request->validate($rules);
        $data['company_id'] = $companyId;
        $data['updated_by'] = $userId;

        try {
            $mapping = DB::transaction(function () use ($data, $companyId) {
                return CompanyAccountMapping::updateOrCreate(
                    ['company_id' => $companyId],
                    $data
                );
            });

            return response()->json([
                'success' => true,
                'message' => 'تم حفظ الحسابات الوسيطة بنجاح',
                'data'    => $mapping,
                'code'    => 200,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشل الحفظ: ' . $e->getMessage(),
                'data'    => null,
                'code'    => 500,
            ], 500);
        }
    }
}
