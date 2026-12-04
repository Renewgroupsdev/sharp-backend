<?php

namespace App\Http\Controllers\Api\Web;

use App\Enums\Role;
use App\Http\Controllers\Api\ApiController;
use App\Models\GalleryItem;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The Gallery: event photos and videos. Everyone who is signed in can look at every event. Whoever holds the upload / edit / delete
 * actions manages only what they uploaded (their own events); Admin and Super Admin manage all events.
 * Files are private: each item comes with a signed link (valid a few hours) that <img> and <video> can open directly.
 */
class GalleryController extends ApiController
{
    private const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private const VIDEOS = ['mp4', 'webm', 'mov'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $items = GalleryItem::query()->with('uploader:id,name')
            ->when($request->query('type') && in_array($request->query('type'), ['image', 'video'], true), fn ($q) => $q->where('type', $request->query('type')))
            ->orderByDesc('event_date')->orderByDesc('id')->limit(500)->get();

        return $this->ok(['items' => $items->map(fn (GalleryItem $i) => $this->shape($i))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'event' => ['nullable', 'string', 'max:150'],
            'event_date' => ['nullable', 'date_format:Y-m-d'],
            // Photos up to 8 MB, videos up to 100 MB (the server's upload limit applies as well).
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['file', 'mimes:'.implode(',', [...self::IMAGES, ...self::VIDEOS]), 'max:102400'],
        ], ['files.required' => 'Choose at least one photo or video.', 'files.*.mimes' => 'Upload JPG, PNG, GIF, WebP, MP4, WebM or MOV files.', 'files.*.max' => 'A file is too large (100 MB at most).']);

        // A named event belongs to whoever started it: only that person (or an Admin / Super Admin) adds to it.
        if (! empty($data['event'])) {
            $owner = $this->eventOwner($data['event'], $data['event_date'] ?? null);
            abort_if($owner !== null && ! $this->manageAll($request->user()) && $owner !== $request->user()->id, 403, 'This event was created by someone else. You can only add to your own events.');
        }

        $created = [];
        foreach ($request->file('files') as $n => $file) {
            $ext = strtolower($file->getClientOriginalExtension());
            $video = in_array($ext, self::VIDEOS, true);
            if (! $video && $file->getSize() > 8 * 1024 * 1024) {
                abort(422, 'A photo must be 8 MB or smaller.');
            }
            $count = count($request->file('files'));
            $created[] = GalleryItem::create([
                'title' => $count > 1 ? $data['title'].' ('.($n + 1).')' : $data['title'],
                'description' => $data['description'] ?? null, 'event' => $data['event'] ?? null, 'event_date' => $data['event_date'] ?? null,
                'type' => $video ? 'video' : 'image',
                'file_path' => $file->store('gallery', 'local'),
                'file_name' => Str::limit($file->getClientOriginalName(), 200, ''),
                'mime' => $file->getMimeType() ?: ($video ? 'video/mp4' : 'image/jpeg'),
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);
        }
        $this->audit->record($request->user(), 'Added to the Gallery', $data['title'], count($created).' file(s)');

        return $this->ok(['items' => collect($created)->map(fn (GalleryItem $i) => $this->shape($i->load('uploader:id,name')))->values()], 201);
    }

    public function update(Request $request, GalleryItem $item): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'event' => ['nullable', 'string', 'max:150'],
            'event_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $this->authorizeItem($request->user(), $item);
        $item->update($data);
        $this->audit->record($request->user(), 'Edited a Gallery item', $item->title);

        return $this->ok(['item' => $this->shape($item->load('uploader:id,name'))]);
    }

    public function destroy(Request $request, GalleryItem $item): JsonResponse
    {
        $this->authorizeItem($request->user(), $item);
        Storage::disk('local')->delete($item->file_path);
        $item->delete();
        $this->audit->record($request->user(), 'Removed a Gallery item', $item->title);

        return $this->ok(['message' => 'Removed.']);
    }
    
    public function destroyEvent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['nullable', 'string', 'max:150'],
            'event_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = GalleryItem::query();

        if (!empty($data['event'])) {
            $query->where('event', $data['event']);
        } else {
            $query->whereNull('event');
        }

        if (!empty($data['event_date'])) {
            $query->whereDate('event_date', $data['event_date']);
        } else {
            $query->whereNull('event_date');
        }

        $items = $query->get();

        // Admin and Super Admin delete any event. Everyone else deletes their own: a named event must be theirs entirely,
        // and in the "unassigned" bucket only their own files go.
        $actor = $request->user();
        if (! $this->manageAll($actor)) {
            $mine = $items->where('uploaded_by', $actor->id);
            abort_if(! empty($data['event']) && $mine->count() !== $items->count(), 403, 'You can only delete events you created.');
            $items = $mine->values();
        }

        if ($items->isEmpty()) {
            return response()->json([
                'message' => 'No gallery files found for this event.'
            ], 404);
        }

        // Delete physical files first. Keep database records if a file
        // deletion fails, so the operation is not reported as successful.
        foreach ($items as $item) {
            $disk = Storage::disk('local');

            if ($disk->exists($item->file_path)) {
                if (!$disk->delete($item->file_path)) {
                    return response()->json([
                        'message' => 'Could not delete all event files. Please try again.'
                    ], 500);
                }
            }
        }

        $ids = $items->modelKeys();

        GalleryItem::whereKey($ids)->delete();

        $eventName = $data['event'] ?: 'Unassigned event';

        $this->audit->record(
            $request->user(),
            'Deleted a Gallery event',
            $eventName,
            count($ids).' file(s) deleted'
        );

        return $this->ok([
            'message' => 'Event and its files deleted successfully.',
            'deleted_count' => count($ids),
        ]);
    }

    /** Opened through the signed link; supports ranges so videos can seek. */
    public function file(GalleryItem $item)
    {
        abort_unless(Storage::disk('local')->exists($item->file_path), 404, 'File not found.');

        return response()->file(Storage::disk('local')->path($item->file_path), [
            'Content-Type' => $item->mime, 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.addslashes($item->file_name).'"',
        ]);
    }

    /** Admin and Super Admin manage every event; everyone else only what they uploaded. */
    private function manageAll(User $actor): bool
    {
        return $actor->role->isIn(Role::SuperAdmin, Role::Admin);
    }

    private function canManage(User $actor, GalleryItem $item): bool
    {
        return $this->manageAll($actor) || $item->uploaded_by === $actor->id;
    }

    private function authorizeItem(User $actor, GalleryItem $item): void
    {
        abort_unless($this->canManage($actor, $item), 403, 'You can only change your own photos and videos.');
    }

    /** Who started an event: the uploader of its oldest file (an event is its name plus date), or null when it does not exist yet. */
    private function eventOwner(string $event, ?string $date): ?int
    {
        return GalleryItem::query()->where('event', $event)
            ->when($date, fn ($q) => $q->whereDate('event_date', $date), fn ($q) => $q->whereNull('event_date'))
            ->orderBy('id')->value('uploaded_by');
    }

    /** @return array<string, mixed> */
    private function shape(GalleryItem $i): array
    {
        $actor = request()->user();

        return [
            'can_manage' => $actor ? $this->canManage($actor, $i) : false,
            'id' => $i->id, 'title' => $i->title, 'description' => $i->description, 'event' => $i->event,
            'event_date' => $i->event_date?->toDateString(), 'type' => $i->type, 'file_name' => $i->file_name, 'mime' => $i->mime, 'size' => $i->size,
            'url' => URL::temporarySignedRoute('web.gallery.file', now()->addHours(6), ['item' => $i->id]),
            'uploaded_by' => $i->uploader?->name, 'created_at' => $i->created_at,
        ];
    }
}
