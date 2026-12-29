<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('resume_planned_payment')]
#[Description('Resume a paused planned payment: its upcoming payments are scheduled again from today on and it shows up in the payment lists and totals again.')]
#[IsDestructive(false)]
#[IsIdempotent]
class ResumePlannedPayment extends PlannedPaymentTool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        return $this->setActive($request, true);
    }
}
