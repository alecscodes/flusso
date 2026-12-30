<?php

namespace App\Mcp\Tools;

use App\Http\Requests\AccountStoreRequest;
use App\Services\AccountService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_account')]
#[Description('Create an account. `balance` is the opening balance (default 0); later changes come from transactions only. `alert_threshold` is an optional low-balance alert level.')]
#[IsDestructive(false)]
class CreateAccount extends FlussoTool
{
    /**
     * Create a new create account instance.
     */
    public function __construct(private AccountService $accounts) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $input = $request->all();

        if (is_string($input['currency'] ?? null)) {
            $input['currency'] = strtoupper($input['currency']);
        }

        $data = Validator::validate($input, (new AccountStoreRequest)->rules());

        return Response::json($this->account($this->accounts->createAccount($this->user($request), $data)));
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'currency' => $schema->string()->description('3-letter code, e.g. EUR or RON. Cannot be changed once the account has transactions.')->required(),
            'balance' => $schema->number()->min(0)->description('Opening balance.'),
            'is_savings' => $schema->boolean()->description('Savings accounts are left out of the available balance.'),
            'alert_threshold' => $schema->number()->nullable()->description('Warn when the balance (after what is due) falls to or below this amount, in the account\'s currency. Omit or null for no alert.'),
        ];
    }
}
