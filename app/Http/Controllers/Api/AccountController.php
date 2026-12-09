<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MasterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Account;
use App\Models\Branch;

class AccountController extends Controller
{
    public function __construct(private MasterService $master) {}

    public function index(Request $request)
    {
        $result = $this->master->listAccounts(
            $request->user()->company_id,
            $request->only(['branch_id','account_type','account_nature','final_account','is_active','search'])
        );
        return response()->json($result, $result['code']);
    }

    public function tree(Request $request)
    {
        $result = $this->master->getAccountsTree($request->user()->company_id, $request->branch_id);
        return response()->json($result, $result['code']);
    }

    public function show(Request $request, int $id)
    {
        $result = $this->master->getAccountById($id, $request->user()->company_id);
        return response()->json($result, $result['code']);
    }

    public function byAccNo(Request $request, string $accNo)
    {
        $result = $this->master->getAccountByAccNo($accNo, $request->user()->company_id, $request->branch_id);
        return response()->json($result, $result['code']);
    }

    public function byName(Request $request, string $name)
    {
        $result = $this->master->getAccountsByName($name, $request->user()->company_id, $request->branch_id);
        return response()->json($result, $result['code']);
    }

    public function create(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $result = $this->master->generateSubAccountNo(
                $request->user()->company_id,
                $request->branch_id,
                (string)$request->father_acc_no
            );
            return response()->json($result, $result['code']);
        });
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'branch_id'      => 'required|integer',
            'acc_no'         => 'required|string|max:50',
            'name'           => 'required|string|max:200',
            'father_acc_no'  => 'nullable|string|max:50',
            'account_nature' => 'nullable|in:debit,credit',
            'final_account'  => 'nullable|in:الميزانية العمومية,الأرباح والخسائر',
            'is_active'      => 'nullable|integer|in:0,1',
            'notes'          => 'nullable|string|max:500',
        ]);
        $data['company_id'] = $request->user()->company_id;
        $data['user_id']    = $request->user()->id;
        $result = $this->master->createAccount($data);
        return response()->json($result, $result['code']);
    }

    public function edit(Request $request, int $id)
    {
        $result = $this->master->getAccountById($id, $request->user()->company_id);
        return response()->json($result, $result['code']);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'acc_no'         => 'sometimes|string|max:50',
            'name'           => 'sometimes|string|max:200',
            'father_acc_no'  => 'sometimes|nullable|string|max:50',
            'account_nature' => 'sometimes|in:debit,credit',
            'final_account'  => 'sometimes|in:الميزانية العمومية,الأرباح والخسائر',
            'is_active'      => 'sometimes|integer|in:0,1',
            'notes'          => 'nullable|string|max:500',
        ]);
        $data['user_id'] = $request->user()->id;
        $result = $this->master->updateAccount($id, $request->user()->company_id, $data);
        return response()->json($result, $result['code']);
    }

    public function destroy(Request $request, int $id)
    {
        $result = $this->master->deleteAccount($id, $request->user()->company_id);
        return response()->json($result, $result['code']);
    }

    // ============================================================
    //             دوال تقرير أرصدة الحسابات
    // ============================================================

        public function reportOptions(Request $request)
    {
        $companyId = (int) $request->user()->company_id;

        $mainAccounts = Account::where('company_id', $companyId)
            ->whereIn('account_level', [1, 2])
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'account_level']);

        $subAccounts = Account::where('company_id', $companyId)
            ->where('account_level', '>=', 3)
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'account_level']);

        return response()->json([
            'success'       => true,
            'branches'      => Branch::where('company_id', $companyId)->where('is_active', 1)->orderBy('id')->get(['id', 'name']),
            'main_accounts' => $mainAccounts,
            'sub_accounts'  => $subAccounts,
        ]);
    }

    public function balances(Request $request)
    {
        $companyId    = (int) $request->user()->company_id;
        $branchId     = $request->filled('branch_id') ? (int) $request->branch_id : null;
        $fromDate     = $request->filled('from') ? $request->from : null;
        $toDate       = $request->filled('to') ? $request->to : null;
        $search       = $request->filled('search') ? trim((string) $request->search) : null;

        $types        = $request->input('types', []);
        $mainAccounts = $request->input('main_accounts', []);
        $subAccounts  = $request->input('sub_accounts', []);
        $balanceType  = $request->input('balance_type', 'all');
        $hideZero     = $request->boolean('hide_zero', true);
        $hidePrevious = $request->boolean('hide_previous', false);

        if (is_array($types) && count($types) === 0) {
            return response()->json([
                'success' => true,
                'data'    => [],
                'totals'  => ['debit' => 0, 'credit' => 0, 'gold_debit' => 0, 'gold_credit' => 0],
            ]);
        }

        $allAccounts = Account::where('company_id', $companyId)
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'account_nature', 'account_level', 'father_acc_no']);

        if ($allAccounts->isEmpty()) {
            return response()->json([
                'success' => true,
                'data'    => [],
                'totals'  => ['debit' => 0, 'credit' => 0, 'gold_debit' => 0, 'gold_credit' => 0],
            ]);
        }

        $parentAccNos = $allAccounts->pluck('father_acc_no')->filter()->flip();

        $entriesQuery = DB::table('journal_entry_details')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_details.journal_id')
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->whereIn('journal_entry_details.account_id', $allAccounts->pluck('id'));

        if ($branchId) {
            $entriesQuery->where('journal_entries.branch_id', $branchId);
        }
        if ($toDate) {
            $entriesQuery->whereDate('journal_entries.journal_date', '<=', $toDate);
        }

        if ($fromDate) {
            $entriesQuery->selectRaw('
                journal_entry_details.account_id,
                SUM(CASE WHEN DATE(journal_entries.journal_date) < ? THEN journal_entry_details.debit_amount ELSE 0 END) as prev_debit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) < ? THEN journal_entry_details.credit_amount ELSE 0 END) as prev_credit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) < ? THEN journal_entry_details.gold_debit ELSE 0 END) as prev_gold_debit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) < ? THEN journal_entry_details.gold_credit ELSE 0 END) as prev_gold_credit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) >= ? THEN journal_entry_details.debit_amount ELSE 0 END) as period_debit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) >= ? THEN journal_entry_details.credit_amount ELSE 0 END) as period_credit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) >= ? THEN journal_entry_details.gold_debit ELSE 0 END) as period_gold_debit,
                SUM(CASE WHEN DATE(journal_entries.journal_date) >= ? THEN journal_entry_details.gold_credit ELSE 0 END) as period_gold_credit
            ', [
                $fromDate, $fromDate, $fromDate, $fromDate,
                $fromDate, $fromDate, $fromDate, $fromDate,
            ]);
        } else {
            $entriesQuery->selectRaw('
                journal_entry_details.account_id,
                0 as prev_debit,
                0 as prev_credit,
                0 as prev_gold_debit,
                0 as prev_gold_credit,
                SUM(journal_entry_details.debit_amount) as period_debit,
                SUM(journal_entry_details.credit_amount) as period_credit,
                SUM(journal_entry_details.gold_debit) as period_gold_debit,
                SUM(journal_entry_details.gold_credit) as period_gold_credit
            ');
        }

        $rawSums = $entriesQuery->groupBy('journal_entry_details.account_id')->get()->keyBy('account_id');

        $map = [];
        foreach ($allAccounts as $acc) {
            $s = $rawSums->get($acc->id);
            $prevD  = (float) ($s->prev_debit ?? 0);
            $prevC  = (float) ($s->prev_credit ?? 0);
            $prevGD = (float) ($s->prev_gold_debit ?? 0);
            $prevGC = (float) ($s->prev_gold_credit ?? 0);

            $perD  = (float) ($s->period_debit ?? 0);
            $perC  = (float) ($s->period_credit ?? 0);
            $perGD = (float) ($s->period_gold_debit ?? 0);
            $perGC = (float) ($s->period_gold_credit ?? 0);

            $map[(string) $acc->acc_no] = [
                'id'                => $acc->id,
                'acc_no'            => (string) $acc->acc_no,
                'name'              => $acc->name,
                'account_nature'    => $acc->account_nature,
                'account_level'     => (int) $acc->account_level,
                'father_acc_no'     => $acc->father_acc_no ? (string) $acc->father_acc_no : null,
                'is_leaf'           => !$parentAccNos->has((string) $acc->acc_no),
                'total_debit'       => $hidePrevious ? $perD  : ($prevD + $perD),
                'total_credit'      => $hidePrevious ? $perC  : ($prevC + $perC),
                'total_gold_debit'  => $hidePrevious ? $perGD : ($prevGD + $perGD),
                'total_gold_credit' => $hidePrevious ? $perGC : ($prevGC + $perGC),
            ];
        }

        foreach ($allAccounts->sortByDesc('account_level') as $acc) {
            $accNo = (string) $acc->acc_no;
            $father = $map[$accNo]['father_acc_no'];
            if ($father && isset($map[$father])) {
                $map[$father]['total_debit']       += $map[$accNo]['total_debit'];
                $map[$father]['total_credit']      += $map[$accNo]['total_credit'];
                $map[$father]['total_gold_debit']  += $map[$accNo]['total_gold_debit'];
                $map[$father]['total_gold_credit'] += $map[$accNo]['total_gold_credit'];
            }
        }

        $matchesFilter = function (array $row) use ($types, $mainAccounts, $subAccounts, $search): bool {
            if ($search !== null && $search !== '') {
                $hit = mb_stripos($row['name'], $search) !== false
                    || mb_stripos($row['acc_no'], $search) !== false;
                if (!$hit) return false;
            }

            if (!empty($subAccounts) && is_array($subAccounts)) {
                if (!in_array($row['acc_no'], $subAccounts, true)) return false;
            }

            if (!empty($mainAccounts) && is_array($mainAccounts)) {
                $matchedMain = false;
                foreach ($mainAccounts as $prefix) {
                    if (str_starts_with($row['acc_no'], (string) $prefix)) {
                        $matchedMain = true;
                        break;
                    }
                }
                if (!$matchedMain) return false;
            }

            if (!empty($types) && is_array($types)) {
                $accNo = $row['acc_no'];
                $matchedType = false;
                foreach ($types as $type) {
                    $ok = match ($type) {
                        'revenue'   => str_starts_with($accNo, '4'),
                        'expense'   => str_starts_with($accNo, '3') || str_starts_with($accNo, '5'),
                        'banks'     => str_starts_with($accNo, '122'),
                        'customers' => str_starts_with($accNo, '123'),
                        'suppliers' => str_starts_with($accNo, '261'),
                        'cash'      => str_starts_with($accNo, '121'),
                        'employees' => str_starts_with($accNo, '253'),
                        default     => false,
                    };
                    if ($ok) {
                        $matchedType = true;
                        break;
                    }
                }
                if (!$matchedType) return false;
            }

            return true;
        };

        $results = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $totalGoldDebit = 0.0;
        $totalGoldCredit = 0.0;

        foreach ($allAccounts as $acc) {
            $row = $map[(string) $acc->acc_no];
            if (!$matchesFilter($row)) continue;

            $hasCash = ($row['total_debit'] != 0.0 || $row['total_credit'] != 0.0);
            $hasGold = ($row['total_gold_debit'] != 0.0 || $row['total_gold_credit'] != 0.0);

            if ($hideZero && !$hasCash && !$hasGold) continue;
            if ($balanceType === 'cash' && !$hasCash) continue;
            if ($balanceType === 'gold' && !$hasGold) continue;

            $typeText = match ($balanceType) {
                'cash'  => 'ريال',
                'gold'  => 'ذهب',
                default => ($hasCash && $hasGold) ? 'ريال وذهب' : ($hasCash ? 'ريال' : ($hasGold ? 'ذهب' : '—')),
            };

            $isDebitNature = ($acc->account_nature === 'debit');
            $balance = $isDebitNature
                ? ($row['total_debit'] - $row['total_credit'])
                : ($row['total_credit'] - $row['total_debit']);

            $goldBalance = $isDebitNature
                ? ($row['total_gold_debit'] - $row['total_gold_credit'])
                : ($row['total_gold_credit'] - $row['total_gold_debit']);

            $results[] = [
                'id'                => $row['id'],
                'acc_no'            => $row['acc_no'],
                'name'              => $row['name'],
                'account_nature'    => $row['account_nature'],
                'account_level'     => $row['account_level'],
                'type'              => $typeText,
                'total_debit'       => round($row['total_debit'], 2),
                'total_credit'      => round($row['total_credit'], 2),
                'balance'           => round($balance, 2),
                'total_gold_debit'  => round($row['total_gold_debit'], 3),
                'total_gold_credit' => round($row['total_gold_credit'], 3),
                'gold_balance'      => round($goldBalance, 3),
            ];

            if ($row['is_leaf']) {
                $totalDebit      += $row['total_debit'];
                $totalCredit     += $row['total_credit'];
                $totalGoldDebit  += $row['total_gold_debit'];
                $totalGoldCredit += $row['total_gold_credit'];
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $results,
            'totals'  => [
                'debit'       => round($totalDebit, 2),
                'credit'      => round($totalCredit, 2),
                'gold_debit'  => round($totalGoldDebit, 3),
                'gold_credit' => round($totalGoldCredit, 3),
            ],
        ]);
    }
}
