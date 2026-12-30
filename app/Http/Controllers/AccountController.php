<?php

namespace App\Http\Controllers;

use App\Http\Requests\AccountStoreRequest;
use App\Http\Requests\AccountUpdateRequest;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\AccountService;
use App\Services\CategoryService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    /**
     * Create a new account controller instance.
     */
    public function __construct(
        private AccountService $accountService,
        private CategoryService $categoryService
    ) {}

    /**
     * Show the accounts with their totals.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Account::class);

        $accountSummary = $this->accountService->getAccountSummary($request->user());

        return Inertia::render('Accounts/Index', $accountSummary);
    }

    /**
     * Open a new account.
     */
    public function store(AccountStoreRequest $request): RedirectResponse
    {
        $this->accountService->createAccount($request->user(), $request->validated());

        FlashToast::success('Account created.');

        return redirect()->route('accounts.index');
    }

    /**
     * Show an account with its latest transactions.
     */
    public function show(Account $account, Request $request): Response
    {
        $this->authorize('view', $account);

        $user = $request->user();

        return Inertia::render('Accounts/Show', [
            'account' => $account->setRelation(
                'transactions',
                Transaction::forAccount($account->id)
                    ->with(['account', 'category', 'toAccount', 'files'])
                    ->latest('date')->latest('id')->limit(10)->get(),
            ),
            'accounts' => $this->accountService->getAccountsForUser($user),
            'categories' => $this->categoryService->getCategoriesForUser($user),
        ]);
    }

    /**
     * Change an account.
     */
    public function update(AccountUpdateRequest $request, Account $account): RedirectResponse
    {
        $this->accountService->updateAccount($account, $request->validated());

        FlashToast::success('Account updated.');

        return redirect()->route('accounts.index');
    }

    /**
     * Archive an account; its history stays.
     */
    public function destroy(Account $account): RedirectResponse
    {
        $this->authorize('delete', $account);

        $this->accountService->deleteAccount($account);

        FlashToast::success('Account archived.');

        return redirect()->route('accounts.index');
    }
}
