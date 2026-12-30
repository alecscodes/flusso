<?php

namespace App\Mcp\Tools;

use App\Services\AccountService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_accounts')]
#[Description('List the accounts with id, name, currency, current balance (in the account\'s own currency) whether it is a savings account and its low-balance alert threshold (null when none). Archived accounts are not listed.')]
#[IsReadOnly]
class ListAccounts extends FlussoTool
{
    /**
     * Create a new list accounts instance.
     */
    public function __construct(private AccountService $accounts) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        return Response::json($this->accounts->getAccountsForUser($this->user($request))->map(fn ($account) => $this->account($account))->all());
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
