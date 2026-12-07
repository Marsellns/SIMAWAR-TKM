<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An uploaded Excel file kept privately between its preview and the admin's
 * confirmation. Only the uploader can see or confirm it, and it expires.
 */
final class PendingImport
{
    public const DISK = 'private';

    public const DIRECTORY = 'imports/pending';

    public const TTL_MINUTES = 30;

    /** Store the file and its preview summary; returns the confirmation token. */
    public static function store(UploadedFile $file, string $dataset, int $userId, array $preview): string
    {
        $token = (string) Str::uuid();
        $extension = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        $path = $file->storeAs(self::DIRECTORY, $token.'.'.$extension, self::DISK);

        Cache::put(self::key($token), [
            'dataset' => $dataset,
            'user_id' => $userId,
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType(),
            'created_at' => now()->toIso8601String(),
            'preview' => $preview,
        ], now()->addMinutes(self::TTL_MINUTES));

        return $token;
    }

    /** The pending upload, only when it belongs to this dataset and user and still exists. */
    public static function find(string $token, string $dataset, int $userId): ?array
    {
        $pending = Cache::get(self::key($token));
        if (! is_array($pending) || $pending['dataset'] !== $dataset || (int) $pending['user_id'] !== $userId
            || ! Storage::disk(self::DISK)->exists($pending['path'])) {
            return null;
        }

        return $pending;
    }

    public static function file(array $pending): UploadedFile
    {
        return new UploadedFile(
            Storage::disk(self::DISK)->path($pending['path']),
            $pending['name'],
            $pending['mime'] ?? null,
            null,
            true,
        );
    }

    public static function forget(string $token, ?array $pending = null): void
    {
        $pending ??= Cache::get(self::key($token));
        if (is_array($pending) && isset($pending['path'])) {
            Storage::disk(self::DISK)->delete($pending['path']);
        }
        Cache::forget(self::key($token));
    }

    /** Delete abandoned pending files older than one day. */
    public static function prune(): int
    {
        $disk = Storage::disk(self::DISK);
        $cutoff = now()->subDay()->getTimestamp();
        $removed = 0;
        foreach ($disk->files(self::DIRECTORY) as $path) {
            if ($disk->lastModified($path) < $cutoff && $disk->delete($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function key(string $token): string
    {
        return 'pending-import:'.$token;
    }
}
