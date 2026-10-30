<?php

namespace App\Services\Assistant;

use InvalidArgumentException;

final class AssistantActionRegistry
{
    public function __construct(private AssistantDomainActions $actions) {}

    /** @return list<string> */
    public function names(): array
    {
        return [
            'booking.search.v1', 'booking.details.v1', 'payment.outstanding.v1', 'leave.balance.v1', 'leave.pending.v1', 'work.attention.v1', 'module.records.v1',
            'assistant.help.v1', 'assistant.unsupported.v1', 'report.sql.v1', 'booking.create_quote.v1', 'booking.update_quote.v1', 'booking.confirm.v1', 'booking.share_quote_whatsapp.v1',
            'payment.record_receipt.v1', 'payment.allocate_deposit.v1', 'leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1',
            'payroll.list.v1', 'payroll.period.open.v1', 'payroll.line.save.v1', 'package.create.v1', 'package.update.v1', 'package.itinerary.save.v1',
            'travel.enquiry.save.v1', 'travel.traveller.save.v1', 'travel.workflow.read.v1', 'travel.workflow.prepare.v1',
        ];
    }

    public function get(string $name): AssistantAction
    {
        if (! in_array($name, $this->names(), true)) {
            throw new InvalidArgumentException('Unregistered assistant action.');
        }

        return new RegisteredAssistantAction($name, $this->actions);
    }
}

final class RegisteredAssistantAction implements AssistantAction
{
    public function __construct(private string $actionName, private AssistantDomainActions $operations) {}

    public function name(): string
    {
        return $this->actionName;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function mutates(): bool
    {
        return in_array($this->actionName, ['booking.create_quote.v1', 'booking.update_quote.v1', 'booking.confirm.v1', 'booking.share_quote_whatsapp.v1', 'payment.record_receipt.v1', 'payment.allocate_deposit.v1', 'leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1', 'payroll.period.open.v1', 'payroll.line.save.v1', 'package.create.v1', 'package.update.v1', 'package.itinerary.save.v1', 'travel.enquiry.save.v1', 'travel.traveller.save.v1', 'travel.workflow.prepare.v1'], true);
    }

    public function authorize(AssistantActor $actor, array $arguments): void
    {
        $this->operations->authorize($this->actionName, $actor, $arguments);
    }

    public function validate(AssistantActor $actor, array $arguments, ?string $messageId = null): array
    {
        return $this->operations->validate($this->actionName, $actor, $arguments, $messageId);
    }

    public function preview(AssistantActor $actor, array $arguments): array
    {
        return $this->operations->preview($this->actionName, $actor, $arguments);
    }

    public function fingerprint(AssistantActor $actor, array $arguments): array
    {
        return $this->operations->fingerprint($this->actionName, $actor, $arguments);
    }

    public function execute(AssistantActor $actor, array $arguments, string $idempotencyKey): array
    {
        return $this->operations->execute($this->actionName, $actor, $arguments, $idempotencyKey);
    }

    public function read(AssistantActor $actor, array $arguments): array
    {
        return $this->operations->read($this->actionName, $actor, $arguments);
    }
}
