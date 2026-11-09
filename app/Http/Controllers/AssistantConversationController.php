<?php

namespace App\Http\Controllers;

use App\Jobs\InterpretAssistantMessage;
use App\Services\Assistant\AssistantUsageBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AssistantConversationController extends Controller
{
    public function index(Request $request, AssistantUsageBudget $usageBudget): JsonResponse
    {
        $rows = DB::table('atlas_ai_conversations')->where('account_book_id', $request->attributes->get('atlas.company')->id)
            ->where('user_id', $request->user()->id)->orderByDesc('updated_at')->orderByDesc('id')->get(['id', 'title', 'status', 'updated_at']);

        return response()->json(['conversations' => $rows, 'available' => (bool) config('assistant.enabled'),
            'usage' => $usageBudget->summary($request->attributes->get('atlas.company')->id, $request->user()->id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $id = (string) Str::uuid();
        $now = now();
        DB::table('atlas_ai_conversations')->insert([
            'id' => $id, 'account_book_id' => $request->attributes->get('atlas.company')->id,
            'user_id' => $request->user()->id, 'title' => null, 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return response()->json(['conversation' => ['id' => $id, 'status' => 'ACTIVE'], 'available' => (bool) config('assistant.enabled')], 201);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        $row = $this->conversation($request, $conversation);
        abort_if(DB::table('atlas_ai_messages')->where('conversation_id', $row->id)
            ->whereIn('status', ['QUEUED', 'PROCESSING'])->exists(), 409,
            'This chat is still being processed. Wait for the reply before deleting it.');

        $attachments = DB::table('atlas_ai_attachments as attachment')
            ->join('atlas_ai_messages as message', 'message.id', '=', 'attachment.message_id')
            ->where('message.conversation_id', $row->id)
            ->get(['attachment.disk', 'attachment.storage_path']);

        DB::transaction(fn () => DB::table('atlas_ai_conversations')->where('id', $row->id)->delete());

        foreach ($attachments as $attachment) {
            Storage::disk($attachment->disk)->delete($attachment->storage_path);
        }

        return response()->json(['deleted' => true, 'conversation_id' => $row->id]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $row = $this->conversation($request, $conversation);
        $messages = DB::table('atlas_ai_messages')->where('conversation_id', $row->id)->orderBy('created_at')->limit(200)->get()
            ->map(function (object $message) use ($request): array {
                $metadata = is_string($message->response_metadata) ? json_decode($message->response_metadata, true) : $message->response_metadata;
                $proposal = isset($metadata['proposal_id']) ? DB::table('atlas_ai_proposals')->where('id', $metadata['proposal_id'])->where('account_book_id', $request->attributes->get('atlas.company')->id)->where('conversation_id', $message->conversation_id)->first() : null;
                $task = isset($metadata['task_id']) ? DB::table('atlas_ai_tasks')->where('account_book_id', $request->attributes->get('atlas.company')->id)->where('id', $metadata['task_id'])
                    ->where('conversation_id', $message->conversation_id)->first(['status', 'workflow_key', 'next_step', 'pause_reason', 'completed_at']) : null;

                return ['id' => $message->id, 'role' => $message->role, 'content' => $message->content, 'status' => $message->status,
                    'metadata' => $metadata, 'proposal' => $proposal ? $this->proposalPayload($proposal) : null,
                    'task' => $task ? ['status' => $task->status, 'workflow' => $task->workflow_key, 'next_step' => $task->next_step,
                        'pause_reason' => $task->pause_reason, 'completed_at' => $task->completed_at] : null,
                    'attachments' => DB::table('atlas_ai_attachments')->where('message_id', $message->id)->get(['id', 'original_name', 'mime_type', 'size_bytes'])];
            })->all();

        return response()->json(['conversation' => ['id' => $row->id, 'title' => $row->title, 'status' => $row->status],
            'messages' => $messages, 'available' => (bool) config('assistant.enabled')]);
    }

    public function status(Request $request, string $conversation): JsonResponse
    {
        $row = $this->conversation($request, $conversation);
        $pending = DB::table('atlas_ai_messages')->where('conversation_id', $row->id)->whereIn('status', ['QUEUED', 'PROCESSING'])->count();
        $pending += DB::table('atlas_ai_proposals')->where('conversation_id', $row->id)->whereIn('status', ['APPROVED', 'EXECUTING'])->count();

        return response()->json(['pending' => $pending > 0, 'pending_count' => $pending, 'available' => (bool) config('assistant.enabled')]);
    }

    public function send(Request $request, string $conversation): JsonResponse
    {
        abort_unless(config('assistant.enabled'), 503, 'Atlas Assistant is currently unavailable.');
        $row = $this->conversation($request, $conversation);
        $data = $request->validate(['content' => ['required', 'string', 'max:'.(int) config('assistant.max_message_characters')]]);
        $id = (string) Str::uuid();
        $now = now();
        DB::transaction(function () use ($id, $row, $data, $now): void {
            DB::table('atlas_ai_messages')->insert(['id' => $id, 'conversation_id' => $row->id, 'role' => 'user',
                'content' => trim($data['content']), 'status' => 'DRAFT', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('atlas_ai_conversations')->where('id', $row->id)->update([
                'title' => $row->title ?: mb_substr(trim($data['content']), 0, 64), 'updated_at' => $now,
            ]);
        });

        return response()->json(['message_id' => $id, 'status' => 'DRAFT'], 201);
    }

    public function process(Request $request, string $message): JsonResponse
    {
        abort_unless(config('assistant.enabled'), 503, 'Atlas Assistant is currently unavailable.');
        $row = DB::table('atlas_ai_messages as message')->join('atlas_ai_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.id', $message)->where('message.role', 'user')->where('conversation.account_book_id', $request->attributes->get('atlas.company')->id)
            ->where('conversation.user_id', $request->user()->id)->first(['message.id', 'message.status']);
        abort_unless($row, 404);
        abort_unless($row->status === 'DRAFT', 409, 'This message has already been submitted.');
        DB::table('atlas_ai_messages')->where('id', $message)->update(['status' => 'QUEUED', 'updated_at' => now()]);
        InterpretAssistantMessage::dispatch($message);

        return response()->json(['message_id' => $message, 'status' => 'QUEUED'], 202);
    }

    public function attachment(Request $request, string $message): JsonResponse
    {
        abort_unless(config('assistant.enabled'), 503, 'Atlas Assistant is currently unavailable.');
        $messageRow = DB::table('atlas_ai_messages as message')->join('atlas_ai_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.id', $message)->where('message.role', 'user')->where('conversation.account_book_id', $request->attributes->get('atlas.company')->id)
            ->where('conversation.user_id', $request->user()->id)->first(['message.id', 'message.status', 'conversation.account_book_id']);
        abort_unless($messageRow, 404);
        abort_unless($messageRow->status === 'DRAFT', 409, 'Attachments can only be added before the message is submitted.');

        return $this->storeAttachment($request, $messageRow, (int) config('assistant.max_attachment_kilobytes'));
    }

    public function storeAttachment(Request $request, object $messageRow, int $maxKilobytes): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:'.$maxKilobytes, 'mimes:pdf,png,jpg,jpeg']]);
        $file = $data['file'];
        $mime = $file->getMimeType();
        $signature = file_get_contents($file->getRealPath(), false, null, 0, 8);
        $extension = match (true) {
            $mime === 'application/pdf' && str_starts_with($signature, '%PDF-') => 'pdf',
            $mime === 'image/png' && $signature === "\x89PNG\r\n\x1a\n" => 'png',
            $mime === 'image/jpeg' && str_starts_with($signature, "\xff\xd8\xff") => 'jpg',
            default => null,
        };
        if (! $extension) {
            throw ValidationException::withMessages(['file' => 'Upload a valid PDF, PNG or JPG file.']);
        }
        $storagePath = 'atlas-ai-attachments/'.$messageRow->account_book_id.'/'.Str::uuid().'.'.$extension;
        if (! Storage::disk('local')->put($storagePath, file_get_contents($file->getRealPath()))) {
            throw ValidationException::withMessages(['file' => 'The attachment could not be stored.']);
        }
        $id = (string) Str::uuid();
        DB::table('atlas_ai_attachments')->insert([
            'id' => $id, 'account_book_id' => $messageRow->account_book_id, 'message_id' => $messageRow->id,
            'disk' => 'local', 'storage_path' => $storagePath,
            'original_name' => mb_substr(basename(preg_replace('/[\x00-\x1F]/', '', $file->getClientOriginalName())), 0, 180),
            'mime_type' => $mime, 'size_bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['attachment' => ['id' => $id, 'name' => basename($file->getClientOriginalName()), 'mime_type' => $mime]], 201);
    }

    private function conversation(Request $request, string $id): object
    {
        return DB::table('atlas_ai_conversations')->where('id', $id)
            ->where('account_book_id', $request->attributes->get('atlas.company')->id)->where('user_id', $request->user()->id)->firstOrFail();
    }

    private function proposalPayload(object $proposal): array
    {
        foreach (['arguments', 'preview', 'missing_fields', 'warnings', 'side_effects', 'target_fingerprint'] as $column) {
            $proposal->{$column} = is_string($proposal->{$column}) ? json_decode($proposal->{$column}, true) : $proposal->{$column};
        }

        return ['id' => $proposal->id, 'action_name' => $proposal->action_name, 'status' => $proposal->status,
            'revision' => (int) $proposal->revision, 'content_hash' => $proposal->content_hash, 'arguments' => $proposal->arguments,
            'preview' => $proposal->preview, 'missing_fields' => $proposal->missing_fields, 'warnings' => $proposal->warnings,
            'side_effects' => $proposal->side_effects, 'expires_at' => $proposal->expires_at];
    }
}
