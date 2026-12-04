<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\GalleryItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PermissionTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Gallery and event gallery (spec sections 20-21).
 *
 * The table keeps one row per file with `event` (name) and `event_date`. The spec's "event" is an album: all rows that
 * share the same event name and date (both may be empty). Its id is the first 16 hex characters of sha1("{event}|{date}"),
 * so it stays the same while files are added or removed and needs no extra table; an album has no row of its own and
 * disappears with its last file. Files are private and opened through the signed `web.gallery.file` link.
 * Who: everyone views; upload / add / rename are staff (super admin, admin, OB); delete is super admin and admin;
 * each also needs its a_gallery_* permission. Limits are the same as the web gallery.
 */
class GalleryController extends MobileAppController
{
    private const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private const VIDEOS = ['mp4', 'webm', 'mov'];

    private const MAX_FILES = 20;

    private const IMAGE_MB = 8;

    private const VIDEO_MB = 100;

    private const TYPES = ['photo' => 'image', 'video' => 'video'];

    public function __construct(private readonly AuditLogger $audit, private readonly PermissionTree $permissions) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $this->validate($request, [
                'type' => ['nullable', 'in:all,photo,video'],
                'event' => ['nullable', 'regex:/^(all|[0-9a-f]{16})$/'],
            ], ['event.regex' => 'Choose a valid event.']);
            $type = $this->filterValue($request, 'type');
            $only = $this->filterValue($request, 'event');
            $caps = $this->caps($this->actor($request));

            $albums = $this->albums();
            $kind = $type ? self::TYPES[$type] : null;
            $visible = $albums
                ->when($only, fn (Collection $c) => $c->only([$only]))
                ->filter(fn (Collection $rows) => $kind === null || $rows->contains('type', $kind));
            $files = $visible->flatten(1)->when($kind, fn (Collection $c) => $c->where('type', $kind));

            $options = $albums->map(fn (Collection $rows) => [$this->title($rows), $rows->count()])->all();

            return $this->listResponse(
                $request,
                $visible->map(fn (Collection $rows, string $id) => $this->eventShape($id, $rows, $caps, $kind))->values(),
                ['title', 'event_name', 'description'],
                [
                    $this->stat('events', 'Events', $visible->count(), 'gallery'),
                    $this->stat('photos', 'Photos', $files->where('type', 'image')->count(), 'image', 'green'),
                    $this->stat('videos', 'Videos', $files->where('type', 'video')->count(), 'video', 'purple'),
                ],
                [$this->typeFilter($albums->flatten(1), $type), $this->filter('event', 'Event', $options, 'All events', 'calendar', 'select', $only)],
                [],
                $this->capabilities($caps),
            );
        });
    }

    public function show(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $this->validate($request, ['type' => ['nullable', 'in:all,photo,video']]);
            $type = $this->filterValue($request, 'type');
            $rows = $this->album($id);
            $caps = $this->caps($this->actor($request));

            return $this->success([
                'item' => $this->eventShape($id, $rows, $caps, $type ? self::TYPES[$type] : null),
                'filters' => [$this->typeFilter($rows, $type)],
                'capabilities' => $this->capabilities($caps),
            ]);
        });
    }

    public function store(Request $request, string $role_id): JsonResponse
    {
        $stored = [];
        $response = $this->write(function () use ($request, &$stored) {
            $actor = $this->actor($request);
            if (! $this->caps($actor)['upload']) {
                throw MobileApiException::forbidden('You cannot upload to the gallery.');
            }
            $data = $this->validate($request, [
                'title' => ['required', 'string', 'max:150'],
                'event_name' => ['nullable', 'string', 'max:150'],
                'date' => ['nullable', 'date_format:Y-m-d'],
                'description' => ['nullable', 'string', 'max:2000'],
                'files' => $this->fileRules(),
            ], $this->fileMessages());

            $event = $data['event_name'] ?? $data['title'];
            $date = $data['date'] ?? now()->toDateString();
            $this->saveFiles($request, $actor, $data['title'], $data['description'] ?? null, $event, $date, $stored);
            $this->audit->record($actor, 'Added to the Gallery', $data['title'], count($stored).' file(s)');

            return $this->created(['item' => $this->eventShape($this->albumId($event, $date), $this->rowsFor($event, $date), $this->caps($actor))], 'Event created.');
        });

        return $this->settle($response, $stored, []);
    }

    public function addItems(Request $request, string $role_id, string $id): JsonResponse
    {
        $stored = [];
        $response = $this->write(function () use ($request, $id, &$stored) {
            $actor = $this->actor($request);
            if (! $this->caps($actor)['add']) {
                throw MobileApiException::forbidden('You cannot add files to an event.');
            }
            $rows = $this->album($id);
            $data = $this->validate($request, [
                'title' => ['nullable', 'string', 'max:150'],
                'files' => $this->fileRules(),
            ], $this->fileMessages());

            $first = $rows->first();
            $date = $first->event_date?->toDateString();
            $title = $data['title'] ?? $this->title($rows);
            $this->saveFiles($request, $actor, $title, $rows->pluck('description')->filter()->first(), $first->event, $date, $stored);
            $this->audit->record($actor, 'Added to the Gallery', $title, count($stored).' file(s)');

            return $this->created(['item' => $this->eventShape($id, $this->rowsFor($first->event, $date), $this->caps($actor))], 'Files added.');
        });

        return $this->settle($response, $stored, []);
    }

    public function renameItem(Request $request, string $role_id, string $id, string $item_id): JsonResponse
    {
        return $this->write(function () use ($request, $id, $item_id) {
            $actor = $this->actor($request);
            if (! $this->caps($actor)['rename']) {
                throw MobileApiException::forbidden('You cannot rename gallery files.');
            }
            $item = $this->itemOf($id, (int) $item_id);
            $data = $this->validate($request, ['title' => ['required', 'string', 'max:150']], ['title.required' => 'Enter a title.']);

            $item->update(['title' => $data['title']]);
            $this->audit->record($actor, 'Edited a Gallery item', $item->title);

            return $this->updated(['item' => $this->eventShape($id, $this->album($id), $this->caps($actor))], 'File renamed.');
        });
    }

    public function destroyItem(Request $request, string $role_id, string $id, string $item_id): JsonResponse
    {
        $paths = [];
        $response = $this->write(function () use ($request, $id, $item_id, &$paths) {
            $actor = $this->actor($request);
            if (! $this->caps($actor)['delete_item']) {
                throw MobileApiException::forbidden('You cannot delete gallery files.');
            }
            $item = $this->itemOf($id, (int) $item_id);
            $item->delete();
            $paths[] = $item->file_path;
            $this->audit->record($actor, 'Removed a Gallery item', $item->title);

            $rows = $this->rowsFor($item->event, $item->event_date?->toDateString());

            return $this->success(['item' => $rows->isEmpty() ? null : $this->eventShape($id, $rows, $this->caps($actor))], 'File deleted.', 'DELETED');
        });

        return $this->settle($response, [], $paths);
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        $paths = [];
        $response = $this->write(function () use ($request, $id, &$paths) {
            $actor = $this->actor($request);
            if (! $this->caps($actor)['delete']) {
                throw MobileApiException::forbidden('You cannot delete events.');
            }
            $rows = $this->album($id);
            $paths = $rows->pluck('file_path')->all();
            GalleryItem::whereKey($rows->modelKeys())->delete();
            $this->audit->record($actor, 'Deleted a Gallery event', $this->title($rows), count($paths).' file(s) deleted');

            return $this->deleted($id, 'Event deleted.');
        });

        return $this->settle($response, [], $paths);
    }

    // ---- albums ---------------------------------------------------------------------------------------------------------

    private function albumId(?string $event, ?string $date): string
    {
        return substr(sha1(($event ?? '').'|'.($date ?? '')), 0, 16);
    }

    /** @return Collection<string, Collection<int, GalleryItem>> every album by id, newest first */
    private function albums(): Collection
    {
        return GalleryItem::query()->orderByDesc('event_date')->orderByDesc('id')->get()
            ->groupBy(fn (GalleryItem $i) => $this->albumId($i->event, $i->event_date?->toDateString()));
    }

    /** @return Collection<int, GalleryItem> the files of one album, oldest first */
    private function album(string $id): Collection
    {
        $key = GalleryItem::query()->select('event', 'event_date')->distinct()->get()
            ->first(fn (GalleryItem $i) => $this->albumId($i->event, $i->event_date?->toDateString()) === $id)
            ?? throw MobileApiException::notFound('Event not found.');

        return $this->rowsFor($key->event, $key->event_date?->toDateString());
    }

    /** @return Collection<int, GalleryItem> */
    private function rowsFor(?string $event, ?string $date): Collection
    {
        return GalleryItem::query()
            ->when($event !== null, fn ($q) => $q->where('event', $event), fn ($q) => $q->whereNull('event'))
            ->when($date !== null, fn ($q) => $q->whereDate('event_date', $date), fn ($q) => $q->whereNull('event_date'))
            ->orderBy('id')->get();
    }

    /** A file addressed through its album: another album's file is "not found". */
    private function itemOf(string $albumId, int $itemId): GalleryItem
    {
        $item = GalleryItem::find($itemId);
        if (! $item || $this->albumId($item->event, $item->event_date?->toDateString()) !== $albumId) {
            throw MobileApiException::notFound('File not found.');
        }

        return $item;
    }

    private function title(Collection $rows): string
    {
        $first = $rows->sortBy('id')->first();

        return $first->event ?: $first->title;
    }

    /**
     * @param  Collection<int, GalleryItem>  $rows
     * @param  ?string  $kind  "image" or "video" to list only those files (counts always cover the whole event)
     */
    private function eventShape(string $id, Collection $rows, array $caps, ?string $kind = null): array
    {
        $rows = $rows->sortBy('id')->values();
        $first = $rows->first();
        $cover = $rows->firstWhere('type', 'image');

        return [
            'id' => $id,
            'title' => $this->title($rows),
            'event_name' => $first->event,
            'date' => $first->event_date?->toDateString(),
            'description' => $rows->pluck('description')->filter()->first(),
            'counts' => [
                'files' => $rows->count(),
                'photos' => $rows->where('type', 'image')->count(),
                'videos' => $rows->where('type', 'video')->count(),
            ],
            'cover_url' => $cover ? $this->signed($cover) : null,
            'items' => $rows->when($kind, fn (Collection $c) => $c->where('type', $kind))->map(fn (GalleryItem $i) => [
                'id' => (string) $i->id,
                'title' => $i->title,
                'file_name' => $i->file_name,
                'type' => $i->type === 'video' ? 'video' : 'photo',
                'size_bytes' => $i->size,
                'url' => $this->signed($i),
                'thumb_url' => $i->type === 'image' ? $this->signed($i) : null,
                'actions' => array_values(array_filter([$caps['rename'] ? 'rename' : null, $caps['delete_item'] ? 'delete' : null])),
            ])->values()->all(),
            'actions' => array_values(array_filter(['view', $caps['add'] ? 'upload' : null, $caps['delete'] ? 'delete' : null])),
        ];
    }

    private function signed(GalleryItem $item): string
    {
        return URL::temporarySignedRoute('web.gallery.file', now()->addHours(6), ['item' => $item->id]);
    }

    private function typeFilter(Collection $files, ?string $value): array
    {
        return $this->filter('type', 'Type', [
            'photo' => ['Photos', $files->where('type', 'image')->count()],
            'video' => ['Videos', $files->where('type', 'video')->count()],
        ], 'Photos and videos', 'filter', 'select', $value);
    }

    // ---- who may do what -------------------------------------------------------------------------------------------------

    /** @return array{upload: bool, add: bool, rename: bool, delete_item: bool, delete: bool} */
    private function caps(User $actor): array
    {
        $role = $actor->role;
        $staff = in_array($role, [Role::SuperAdmin, Role::Admin, Role::Ob], true);
        $admin = in_array($role, [Role::SuperAdmin, Role::Admin], true);
        $has = fn (string $slug) => $this->permissions->allows($role->value, $slug);

        return [
            'upload' => $staff && $has('a_gallery_media.upload'),
            'add' => $staff && $has('a_gallery_media.upload') && $has('a_gallery_albums.addto'),
            'rename' => $staff && $has('a_gallery_media.details'),
            'delete_item' => $admin && $has('a_gallery_media.remove'),
            'delete' => $admin && $has('a_gallery_albums.remove'),
        ];
    }

    private function capabilities(array $caps): array
    {
        return [
            'upload' => $caps['upload'],
            'rename' => $caps['rename'],
            'delete' => $caps['delete'],
            'limits' => [
                'max_files' => self::MAX_FILES,
                'image_mb' => self::IMAGE_MB,
                'video_mb' => self::VIDEO_MB,
                'formats' => [...self::IMAGES, ...self::VIDEOS],
            ],
        ];
    }

    // ---- files ---------------------------------------------------------------------------------------------------------------

    /** @return array<int, mixed> rules of `files`; a bad file is reported on `files` itself */
    private function fileRules(): array
    {
        $allowed = [...self::IMAGES, ...self::VIDEOS];

        return ['required', 'array', 'min:1', 'max:'.self::MAX_FILES, function (string $attribute, mixed $files, \Closure $fail) use ($allowed): void {
            foreach ((array) $files as $file) {
                if (! $file instanceof UploadedFile || ! $file->isValid()) {
                    $fail('A file could not be uploaded. Try again.');

                    return;
                }
                $ext = strtolower($file->getClientOriginalExtension());
                if (! in_array($ext, $allowed, true) || Validator::make(['file' => $file], ['file' => 'mimes:'.implode(',', $allowed)])->fails()) {
                    $fail('Upload JPG, PNG, GIF, WebP, MP4, WebM or MOV files.');

                    return;
                }
                $video = in_array($ext, self::VIDEOS, true);
                if ($file->getSize() > ($video ? self::VIDEO_MB : self::IMAGE_MB) * 1024 * 1024) {
                    $fail($video ? 'A video must be '.self::VIDEO_MB.' MB or smaller.' : 'A photo must be '.self::IMAGE_MB.' MB or smaller.');

                    return;
                }
            }
        }];
    }

    private function fileMessages(): array
    {
        return [
            'files.required' => 'Choose at least one photo or video.',
            'files.min' => 'Choose at least one photo or video.',
            'files.max' => 'You can upload up to '.self::MAX_FILES.' files at a time.',
            'title.required' => 'Enter a title.',
        ];
    }

    /**
     * Stores the uploaded files and one row per file, like the web gallery.
     *
     * @param  list<string>  $stored  filled with the paths written, so they can be removed when the transaction fails
     */
    private function saveFiles(Request $request, User $actor, string $title, ?string $description, ?string $event, ?string $date, array &$stored): void
    {
        $files = $request->file('files');
        foreach ($files as $n => $file) {
            $video = in_array(strtolower($file->getClientOriginalExtension()), self::VIDEOS, true);
            $path = $file->store('gallery', 'local');
            $stored[] = $path;
            GalleryItem::create([
                'title' => count($files) > 1 ? $title.' ('.($n + 1).')' : $title,
                'description' => $description, 'event' => $event, 'event_date' => $date,
                'type' => $video ? 'video' : 'image',
                'file_path' => $path,
                'file_name' => Str::limit($file->getClientOriginalName(), 200, ''),
                'mime' => $file->getMimeType() ?: ($video ? 'video/mp4' : 'image/jpeg'),
                'size' => $file->getSize(),
                'uploaded_by' => $actor->id,
            ]);
        }
    }

    /**
     * Files are touched only once the outcome is known: written files are removed when the transaction failed,
     * and the files of deleted rows are removed after the commit.
     *
     * @param  list<string>  $writtenOnFailure
     * @param  list<string>  $deletedOnSuccess
     */
    private function settle(JsonResponse $response, array $writtenOnFailure, array $deletedOnSuccess): JsonResponse
    {
        $paths = $response->isSuccessful() ? $deletedOnSuccess : $writtenOnFailure;
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }

        return $response;
    }
}
