<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Exceptions\MobileApiException;
use App\Http\Controllers\Api\MobileApp\Concerns\PresentsChat;
use App\Models\CommonFloorMessage;
use App\Models\CommunityGroup;
use App\Models\CommunityMessage;
use App\Models\User;
use App\Services\CommunityAccess;
use App\Services\CommunityChatStateService;
use App\Services\CommunityMessageService;
use App\Support\MobileUploadStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Messages of a conversation: paged history, polling, posting (text or one attachment), pins and moderation. Spec section 23. */
class ChatMessageController extends MobileAppController
{
    use PresentsChat;

    private const AUTHOR = 'author:id,public_id,name,role,avatar_initials,avatar_color';

    public function __construct(
        private readonly CommunityMessageService $messages,
        private readonly CommunityChatStateService $states,
        private readonly CommunityAccess $access,
    ) {}

    /** `before=<id>` pages back through history, `after=<id>` polls for newer messages; either way the page is oldest first. */
    public function index(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $q = $this->validate($request, [
                'before' => ['nullable', 'integer', 'min:1'],
                'after' => ['nullable', 'integer', 'min:1'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            ], ['limit.max' => 'Limit must be 100 or less.']);
            if (isset($q['before'], $q['after'])) {
                throw MobileApiException::invalid('after', 'Use either before or after, not both.');
            }
            $limit = (int) ($q['limit'] ?? 30);

            $query = $this->query($group)->with(self::AUTHOR);
            if (isset($q['after'])) {
                $rows = $query->where('id', '>', $q['after'])->orderBy('id')->limit($limit)->get();
                $cursor = null;
            } else {
                $rows = $query->when(isset($q['before']), fn (Builder|Relation $b) => $b->where('id', '<', $q['before']))
                    ->orderByDesc('id')->limit($limit + 1)->get();
                $older = $rows->count() > $limit;
                $rows = $rows->take($limit)->reverse()->values();
                $cursor = $older ? (string) $rows->first()->id : null;
            }

            $status = $this->statusResolver($user, $group);
            $pins = $this->pinnedIds($user, $group);
            $items = $rows->map(fn ($m) => $this->messageItem($this->shapeMessage($group, $m), $group, $user, in_array($m->id, $pins, true), $status))->all();

            return $this->success(['items' => $items], 'OK', 'OK', 200, ['next_cursor' => $cursor]);
        });
    }

    public function store(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $data = $this->validate($request, [
                'type' => ['nullable', 'in:text,image,video,file'],
                'text' => ['required_without_all:attachment,attachment_id', 'nullable', 'string', 'max:1000'],
                'attachment_id' => ['nullable', 'string', 'max:60'],
                // Same limits as the web chat: an image or a document up to 5 MB.
                'attachment' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip'],
            ], [
                'type.in' => 'Type must be text, image, video or file.',
                'text.required_without_all' => 'Type a message or attach a file.',
                'text.max' => 'Message is too long (1000 characters at most).',
                'attachment.max' => 'A file must be 5 MB or smaller.',
                'attachment.mimes' => 'Attach an image, PDF, Office file, text or zip.',
            ], ['text' => trim((string) $request->input('text')) ?: null] + $request->all());

            $file = $this->attachmentOf($request, $user, $data['attachment_id'] ?? null);
            if (! $file && in_array($data['type'] ?? 'text', ['image', 'video', 'file'], true)) {
                throw MobileApiException::invalid('attachment', 'Attach the '.$data['type'].' to send.');
            }

            $shaped = $this->messages->post($user, $group, (string) ($data['text'] ?? ''), $file);

            return $this->created(['item' => $this->messageItem($shaped, $group, $user, false, $this->statusResolver($user, $group))], 'Message sent.');
        });
    }

    public function destroy(Request $request, string $role_id, string $id, string $message_id): JsonResponse
    {
        return $this->write(function () use ($request, $id, $message_id) {
            $user = $this->actor($request);
            $this->messages->remove($user, $this->resolveGroup($user, $id), (int) $message_id);

            return $this->deleted($message_id, 'Message deleted.');
        });
    }

    public function pin(Request $request, string $role_id, string $id, string $message_id): JsonResponse
    {
        return $this->setPinned($request, $id, $message_id, true);
    }

    public function unpin(Request $request, string $role_id, string $id, string $message_id): JsonResponse
    {
        return $this->setPinned($request, $id, $message_id, false);
    }

    private function setPinned(Request $request, string $id, string $messageId, bool $pinned): JsonResponse
    {
        return $this->write(function () use ($request, $id, $messageId, $pinned) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $this->messages->pin($user, $group, (int) $messageId, $pinned);

            $message = $this->query($group)->with(self::AUTHOR)->find((int) $messageId) ?? throw MobileApiException::notFound('Message not found.');

            return $this->success(
                ['item' => $this->messageItem($this->shapeMessage($group, $message), $group, $user, $pinned, $this->statusResolver($user, $group))],
                $pinned ? 'Pinned.' : 'Unpinned.',
            );
        });
    }

    /** Visible messages of the group, from whichever table it keeps them in. */
    private function query(CommunityGroup $group): Builder|Relation
    {
        return $group->usesFloorMessages() ? CommonFloorMessage::visible() : $group->messages()->visible();
    }

    /** The direct upload, else the file of an earlier POST /uploads (`attachment_id`). */
    private function attachmentOf(Request $request, User $user, ?string $uploadId): ?UploadedFile
    {
        if ($request->file('attachment')) {
            return $request->file('attachment');
        }
        if ($uploadId === null || $uploadId === '') {
            return null;
        }
        $path = MobileUploadStore::find($user, $uploadId) ?? throw MobileApiException::invalid('attachment_id', 'Attachment not found. Upload it again.');
        $disk = Storage::disk('local');

        return new UploadedFile($disk->path($path), basename($path), $disk->mimeType($path) ?: null, null, true);
    }
}
