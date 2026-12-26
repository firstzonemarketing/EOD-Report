<?php

namespace App\Http\Controllers;

use App\Models\PortalRecord;
use App\Services\Portal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File;

class AttachmentController extends Controller
{
    public function __construct(private Portal $portal) {}

    private function record(Request $request, string $module, string $id, bool $write = false): PortalRecord
    {
        abort_unless(in_array($module, ['activities', 'eod', 'projects'], true), 405, 'Attachments are unavailable for this module.');
        $actor = $write ? $this->portal->profile($request->user()?->fresh()) : $request->attributes->get('actor');
        abort_unless($actor, 401, 'Sign in required.');
        $record = $this->portal->scoped($module, $actor)->where('external_id', $id)->firstOrFail();
        if ($write && $module === 'projects') {
            abort_unless($actor['role'] === 'Admin', 403, 'Admin access required.');
        } elseif ($write) {
            $eod = $module === 'eod' ? $record : $this->portal->record('eod', $record->parent_id);
            $this->portal->unlocked($eod->owner, $eod->record_date, $eod->payload, $record->payload);
        }

        return $record;
    }

    public function index(Request $request, string $module, string $id)
    {
        return response()->json(['success' => true, 'data' => $this->record($request, $module, $id)->files()->latest()->get()]);
    }

    public function show(Request $request, string $module, string $id, string $file)
    {
        $attachment = $this->record($request, $module, $id)->files()->findOrFail($file);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->path), 404, 'Attachment unavailable.');
        $inline = str_starts_with($attachment->mime, 'image/') || str_starts_with($attachment->mime, 'video/');

        return response()->file($disk->path($attachment->path), [
            'Content-Type' => $attachment->mime, 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ])->setContentDisposition($inline ? 'inline' : 'attachment', $attachment->name, 'attachment');
    }

    public function store(Request $request, string $module, string $id)
    {
        return $this->save($request, $module, $id, null);
    }

    public function replace(Request $request, string $module, string $id, string $file)
    {
        return $this->save($request, $module, $id, $file);
    }

    private function save(Request $request, string $module, string $id, ?string $file)
    {
        $request->validate(['file' => ['required', File::types(['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'webm', 'pdf'])->max('25mb')]]);
        $upload = $request->file('file');
        $path = $upload->store('attachments', 'local');
        abort_unless($path, 500, 'Attachment could not be stored.');
        $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '_', $upload->getClientOriginalName()) ?: 'attachment';
        try {
            [$saved, $previous] = $this->portal->transaction(function () use ($request, $module, $id, $file, $upload, $path, $name) {
                $files = $this->record($request, $module, $id, true)->files();
                $data = ['path' => $path, 'name' => mb_substr($name, 0, 240), 'mime' => $upload->getMimeType(), 'size' => $upload->getSize()];
                if (! $file) {
                    abort_if($files->count() >= 30, 409, 'Attachment limit reached.');

                    return [$files->create($data), null];
                }
                $entry = $files->findOrFail($file);
                $previous = $entry->path;
                $entry->update($data);

                return [$entry, $previous];
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        if ($previous) {
            Storage::disk('local')->delete($previous);
        }

        return response()->json(['success' => true, 'data' => $saved], $file ? 200 : 201);
    }

    public function destroy(Request $request, string $module, string $id, string $file)
    {
        $path = $this->portal->transaction(function () use ($request, $module, $id, $file) {
            $entry = $this->record($request, $module, $id, true)->files()->findOrFail($file);
            $entry->delete();

            return $entry->path;
        });
        Storage::disk('local')->delete($path);

        return response()->json(['success' => true]);
    }
}
