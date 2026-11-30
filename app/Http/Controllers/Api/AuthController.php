<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\Karat; // ✅ أضفنا هذا الموديل
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuthController extends Controller
{
    public function checkCredentials(Request $request)
    {
        try {
            $data = $request->validate([
                'mobile'   => 'required|string',
                'password' => 'required|string',
            ]);

            $user = User::where('mobile', $data['mobile'])->where('is_active', 1)->first();
            if (!$user || !Hash::check($data['password'], $user->password_hash)) {
                return response()->json([
                    'success' => false,
                    'message' => 'رقم الهاتف أو كلمة المرور غير صحيحة',
                    'data'    => null,
                    'code'    => 401,
                ], 401);
            }

            $company = Company::where('id', $user->company_id)->where('is_active', 1)->first();
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'الشركة غير مفعلة', 'data' => null, 'code' => 403], 403);
            }
            if ($company->subscription_end && $company->subscription_end < now()->toDateString()) {
                return response()->json(['success' => false, 'message' => 'انتهى اشتراك الشركة', 'data' => null, 'code' => 403], 403);
            }

            $branches = Branch::where('company_id', $user->company_id)
                ->where('is_active', 1)
                ->orderBy('is_main', 'desc')
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'is_main']);

            $fiscalYears = FiscalYear::where('company_id', $user->company_id)
                ->where('is_active', 1)
                ->orderByDesc('start_date')
                ->get(['id', 'name', 'start_date', 'end_date', 'is_closed']);

            return response()->json([
                'success' => true,
                'message' => 'بيانات صحيحة، اختر الفرع والسنة المالية',
                'data'    => [
                    'user' => [
                        'id'           => $user->id,
                        'name'         => $user->name,
                        'mobile'       => $user->mobile,
                        'email'        => $user->email,
                        'role'         => $user->role,
                        'company_id'   => $user->company_id,
                        'company_name' => $company->name,
                        'branch_id'    => $user->branch_id,
                    ],
                    'branches'     => $branches,
                    'fiscal_years' => $fiscalYears,
                ],
                'code' => 200,
            ], 200);
        } catch (Throwable $e) {
            Log::error('checkCredentials: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'خطأ: ' . $e->getMessage(), 'data' => null, 'code' => 500], 500);
        }
    }

    public function login(Request $request)
    {
        try {
            $data = $request->validate([
                'mobile'         => 'required|string',
                'password'       => 'required|string',
                'branch_id'      => 'required|integer',
                'fiscal_year_id' => 'required|integer',
            ]);

            $user = User::where('mobile', $data['mobile'])->where('is_active', 1)->first();
            if (!$user || !Hash::check($data['password'], $user->password_hash)) {
                return response()->json(['success' => false, 'message' => 'بيانات الدخول غير صحيحة', 'data' => null, 'code' => 401], 401);
            }

            $company = Company::find($user->company_id);
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'الشركة غير موجودة', 'data' => null, 'code' => 403], 403);
            }

            $branch = Branch::where('id', $data['branch_id'])
                ->where('company_id', $user->company_id)
                ->where('is_active', 1)
                ->first();
            if (!$branch) {
                return response()->json(['success' => false, 'message' => 'الفرع غير صالح', 'data' => null, 'code' => 403], 403);
            }

            $companyInfo = \App\Models\CompanyInfo::where('company_id', $user->company_id)
                ->where('branch_id', $branch->id)
                ->first();

            $companyInfoData = $companyInfo ? array_merge($companyInfo->toArray(), [
                'logo_url' => $companyInfo->logo_path ? asset('storage/'.$companyInfo->logo_path) : null,
            ]) : null;

            $fiscalYear = FiscalYear::where('id', $data['fiscal_year_id'])
                ->where('company_id', $user->company_id)
                ->where('is_active', 1)
                ->first();
            if (!$fiscalYear) {
                return response()->json(['success' => false, 'message' => 'السنة المالية غير صالحة', 'data' => null, 'code' => 403], 403);
            }
            if ($fiscalYear->is_closed) {
                return response()->json(['success' => false, 'message' => 'السنة المالية مغلقة', 'data' => null, 'code' => 403], 403);
            }

            // ✅ جلب الإعدادات الافتراضية واسم العيار من جدول karats
            $settings = CompanySetting::where('company_id', $user->company_id)->first();

            $defaultKaratName = null;
            if ($settings && $settings->default_karat_id) {
                $defaultKaratName = Karat::where('company_id', $user->company_id)
                    ->where('id', $settings->default_karat_id)
                    ->value('name');
            }

            $settingsData = $settings ? [
                'default_karat_name'     => $defaultKaratName, // ✅ الاسم مجلوب من الجدول
                'default_karat_id'       => $settings->default_karat_id,
                'default_store_id'       => $settings->default_store_id,
                'default_branch_id'      => $settings->default_branch_id,
                'default_customer_id'    => $settings->default_customer_id,
                'default_supplier_id'    => $settings->default_supplier_id,
                'default_safe_id'        => $settings->default_safe_id,
                'default_bank_id'        => $settings->default_bank_id,
                'default_cost_center_id' => $settings->default_cost_center_id,
            ] : null;

            $permissions = $this->getUserPermissions($user->id, $user->company_id);

            $user->update([
                'last_login_at' => now(),
                'last_login_ip' => $request->ip(),
                'branch_id'     => $branch->id,
            ]);

            $token = $user->createToken('auth', [
                'company_id'     => $user->company_id,
                'branch_id'      => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
            ])->plainTextToken;

            return response()->json([
                'success' => true,
                'message' => 'تم تسجيل الدخول بنجاح',
                'data'    => [
                    'token'       => $token,
                    'permissions' => $permissions,
                    'user'        => [
                        'id'             => $user->id,
                        'name'           => $user->name,
                        'mobile'         => $user->mobile,
                        'email'          => $user->email,
                        'role'           => $user->role,
                        'company_id'     => $user->company_id,
                        'company_name'   => $company->name,
                        'branch_id'      => $branch->id,
                        'branch_name'    => $branch->name,
                        'fiscal_year_id' => $fiscalYear->id,
                        'fiscal_year'    => $fiscalYear->name,
                    ],
                    'company_info' => $companyInfoData,
                    'settings'     => $settingsData,
                ],
                'code' => 200,
            ], 200);
        } catch (Throwable $e) {
            Log::error('login: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'خطأ: ' . $e->getMessage(), 'data' => null, 'code' => 500], 500);
        }
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $permissions = $this->getUserPermissions($user->id, $user->company_id);

        $branchId = $user->branch_id ?? optional($request->user()->currentAccessToken())->branch_id;

        $info = \App\Models\CompanyInfo::where('company_id', $user->company_id)
            ->where('branch_id', $branchId)
            ->first();

        $companyInfo = $info ? array_merge($info->toArray(), [
            'logo_url' => $info->logo_path ? asset('storage/'.$info->logo_path) : null,
        ]) : null;


        $settings = CompanySetting::where('company_id', $user->company_id)->first();

        $defaultKaratName = null;
        if ($settings && $settings->default_karat_id) {
            $defaultKaratName = Karat::where('company_id', $user->company_id)
                ->where('id', $settings->default_karat_id)
                ->value('name');
        }

        $settingsData = $settings ? [
            'default_karat_name'     => $defaultKaratName, 
            'default_karat_id'       => $settings->default_karat_id,
            'default_store_id'       => $settings->default_store_id,
            'default_branch_id'      => $settings->default_branch_id,
            'default_customer_id'    => $settings->default_customer_id,
            'default_supplier_id'    => $settings->default_supplier_id,
            'default_safe_id'        => $settings->default_safe_id,
            'default_bank_id'        => $settings->default_bank_id,
            'default_cost_center_id' => $settings->default_cost_center_id,
        ] : null;

        return response()->json([
            'success' => true,
            'data'    => [
                'user'         => $user,
                'permissions'  => $permissions,
                'company_info' => $companyInfo,
                'settings'     => $settingsData,
            ],
            'code' => 200,
        ], 200);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['success' => true, 'message' => 'تم الخروج', 'data' => null, 'code' => 200], 200);
    }

    private function getUserPermissions(int $userId, int $companyId): array
    {
        return DB::table('user_roles')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'user_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $userId)
            ->where('user_roles.company_id', $companyId)
            ->pluck('permissions.code')
            ->unique()
            ->values()
            ->all();
    }

    public function checkMobile(Request $request)
    {
        try {
            $data = $request->validate([
                'mobile' => 'required|string',
            ]);

            $user = User::where('mobile', $data['mobile'])->where('is_active', 1)->first();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'رقم الهاتف غير مسجل',
                    'data'    => null,
                    'code'    => 404,
                ], 404);
            }

            $company = Company::where('id', $user->company_id)->where('is_active', 1)->first();
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'الشركة غير مفعلة', 'data' => null, 'code' => 403], 403);
            }
            if ($company->subscription_end && $company->subscription_end < now()->toDateString()) {
                return response()->json(['success' => false, 'message' => 'انتهى اشتراك الشركة', 'data' => null, 'code' => 403], 403);
            }

            $branches = Branch::where('company_id', $user->company_id)
                ->where('is_active', 1)
                ->orderBy('is_main', 'desc')
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'is_main']);

            $fiscalYears = FiscalYear::where('company_id', $user->company_id)
                ->where('is_active', 1)
                ->orderByDesc('start_date')
                ->get(['id', 'name', 'start_date', 'end_date', 'is_closed']);

            return response()->json([
                'success' => true,
                'message' => 'الرقم مسجل',
                'data'    => [
                    'user' => [
                        'id'           => $user->id,
                        'name'         => $user->name,
                        'mobile'       => $user->mobile,
                        'email'        => $user->email,
                        'role'         => $user->role,
                        'company_id'   => $user->company_id,
                        'company_name' => $company->name,
                        'branch_id'    => $user->branch_id,
                    ],
                    'branches'     => $branches,
                    'fiscal_years' => $fiscalYears,
                ],
                'code' => 200,
            ], 200);
        } catch (Throwable $e) {
            Log::error('checkMobile: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'خطأ: ' . $e->getMessage(), 'data' => null, 'code' => 500], 500);
        }
    }
}
