# myAtlas Travel and HR assistant

## Current delivery and verification

This is a staged integration with the existing Laravel assistant, queue, conversation store and proposal approval path. The Laravel AI SDK is the conversational OpenAI client. The earlier Responses API engine remains available behind `ATLAS_AI_ENGINE=responses` for rollback. Tool output is kept as structured server data for the agent and the chat UI; customer-facing assistant replies are prose.

The agent receives a short workflow catalogue filtered by the signed-in user's current permissions, recent conversation messages, and any incomplete proposal in the same company, user and conversation. Live record data is fetched by narrowly scoped Laravel tools. Mutations are validated by the existing domain action services, saved as a revision-bound proposal, and run only through the existing approval controller and proposal executor. The model cannot provide a company or acting user to a tool.

The following matrix describes assistant coverage. “Page workflow” means the existing module remains available and the assistant directs the user there; it does not mean the assistant can perform the workflow.

| Workflow | Assistant status | Current boundary |
| --- | --- | --- |
| Travel enquiries | Read/search | Create, assignment and follow-up edits remain in the Travel module. |
| Customers and travellers | Read/search | Create/update, duplicate review and passenger edits remain in the Travel module. |
| Packages | Read/search | Itinerary and commercial edits remain in the Travel module. |
| Departures and availability | Read/search | The agent does not reserve seats or edit departure capacity. Booking preparation revalidates through the existing service. |
| Quotation preparation | Proposal + approval | Uses the booking quotation service; missing or ambiguous details remain on the proposal. |
| Quote sharing | Proposal + staff hand-off | Opens the existing WhatsApp click-to-chat hand-off; the assistant does not claim delivery. |
| Customer acceptance | Existing portal | Acceptance and signature remain on the customer link. |
| Booking confirmation | Proposal + approval | Requires the existing accepted-quote and departure rules; existing invoice sync remains in the confirmation service. |
| Booking receipts | Proposal + approval | Requires uploaded proof and uses existing receipt/ledger posting. It does not initiate a transfer. |
| Passengers and rooming | Page workflow | No assistant write or room-capacity tool is connected. |
| Tour costing and allotments | Page workflow | No assistant cost, margin or supplier-allotment tool is connected. |
| Commissions | Attention/read context only | No assistant review or status-change tool is connected. |
| Travel reminders | Read/attention | Existing reminders are read through the scoped attention action. |
| Employee records | Read/search | Search exposes the configured non-sensitive columns; employee changes remain in HR. |
| Leave balance and pending leave | Read | Uses the existing leave workflow and configured access. |
| Leave application and decision | Proposal + approval | Uses existing policy, balance, overlap, attachment and approval validation. No business record is written before approval. |
| Claims | Proposal + approval | Uses existing category, evidence and policy validation. Reimbursement payment is not automated. |
| Attendance | Read/search | Clock-in/out and correction requests remain in HR. |
| Overtime | Unavailable to assistant | The repository does not expose a verified policy-driven overtime approval workflow to the assistant. |
| Payroll | Partial, proposal + approval | Period and reviewed line preparation exist. The assistant does not calculate statutory values, approve a run, release payslips or submit forms. |
| Payslips and statutory outputs | Page workflow | Existing HR screens and release controls remain authoritative; no new delivery/submission is connected. |
| Daily briefings and configurable schedules | Not implemented | No personal briefing settings, scheduler command or delivery preference has been added. |

The workflow catalogue is in `config/assistant_workflows.php`; permissions are resolved for the current company on each run. Search field definitions and allowed roles come from `app/Support/AtlasResources.php`. The domain action registry and services remain the authority for data access, validation and side effects.

## Configuration

Keep credentials only in the server environment. Never add `OPENAI_API_KEY` to frontend build variables or source control.

```dotenv
OPENAI_API_KEY=...
ATLAS_AI_ENABLED=true
ATLAS_AI_ENGINE=laravel_ai
ATLAS_AI_PROVIDER=openai
ATLAS_AI_MODEL=gpt-6-luna
ATLAS_AI_MONTHLY_TEXT_BUDGET_MYR=30
ATLAS_AI_QUEUE_CONNECTION=atlas_assistant
ATLAS_AI_TIMEOUT_SECONDS=10
# Optional: path to a trusted CA bundle when PHP cannot use the system CA store.
ATLAS_AI_CA_BUNDLE=/path/to/cacert.pem
```

The provider key is read through the existing `services.openai.api_key` configuration. Check the selected model is enabled for the OpenAI project before rollout. The agent has a four-step ceiling and a 1,200-token per-step output ceiling; the company budget reserves an estimate for the whole bounded run and settles against provider usage when returned.

## Install and run

Use the application's existing PHP version and database. Run migrations before starting a queue worker so task rows and proposal task links exist.

```powershell
composer install --no-interaction
php artisan migrate --force
php artisan config:clear
php artisan queue:work atlas_assistant --queue=atlas-assistant --timeout=55 --tries=2
```

For local scheduled tasks, run a second terminal:

```powershell
php artisan schedule:work
```

The assistant itself is queued through the existing `InterpretAssistantMessage` job. No public URL, webhook or separate agent process is required for OpenAI tool calls. In production, supervise the queue worker and Laravel scheduler using the deployment's process manager; restart workers after configuration or code changes with `php artisan queue:restart`.

## Verify and diagnose

```powershell
php artisan test --compact tests/Feature/AssistantWorkflowTest.php
php artisan queue:failed
```

The assistant queue uses the `atlas_ai_jobs` table configured by the `atlas_assistant` connection. Inspect failed jobs and the task correlation ID before retrying an individual job; do not retry all jobs blindly because unrelated business jobs may have external effects. Never log or display the API key or full private prompts. Confirm `ATLAS_AI_ENABLED`, the model name, budget, database migration, queue worker and OpenAI project access when the assistant is unavailable. Existing forms remain usable when AI is disabled or the usage budget is exhausted.

## Roll back the SDK path

Set `ATLAS_AI_ENGINE=responses`, clear cached config, and restart the assistant worker. This selects the retained legacy Responses API orchestration path; it does not remove conversation or proposal data. Keep the task migration installed during application rollback. Only reverse that migration when no task data needs to be retained and the deployed application code no longer reads `atlas_ai_tasks`.

## Validation still required before calling this complete

The automated suite verifies the existing assistant regression cases plus the SDK queue path, a real SDK-to-Laravel tool invocation using synthetic fixtures, scoped saved tasks, follow-up proposal revision, readable output fallback and SQLite search portability. A bounded live API check is separate from automated tests. Full acceptance still requires the missing Travel/HR actions, task cancellation/recovery UI, daily briefing preferences and scheduler, role-specific approval inbox, secure payslip release integration, and end-to-end real-provider scenarios to be implemented and verified. This change must not be described as full Travel/HR automation or production-ready until those rows are completed.
