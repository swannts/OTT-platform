<?php

namespace App\Support\Content;

use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

final class PublishedContentRevisionData
{
    public const FIELDS = ['name', 'name_bn', 'description', 'description_bn', 'poster_url', 'release_date'];

    /** @param array<string,mixed> $changes @return array<string,mixed> */
    public static function normalize(array $changes): array
    {
        if ($changes === [] || array_diff(array_keys($changes), self::FIELDS) !== []) {
            throw ValidationException::withMessages(['changes' => ['Provide at least one supported metadata field.']]);
        }

        ksort($changes);

        return $changes;
    }

    /** @param array<string,mixed> $changes */
    public static function hash(array $changes): string
    {
        return hash('sha256', json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array{before:array<string,mixed>,after:array<string,mixed>} */
    public static function apply(string $contentType, object $record, object $item, int|string|null $actorId): array
    {
        $changes = self::normalize((array) ($record->proposed_changes ?? []));
        abort_unless($record->revision_kind === 'published_update', 409, 'This submission is not a published-content revision.');
        abort_unless(is_string($record->proposed_changes_hash) && hash_equals($record->proposed_changes_hash, self::hash($changes)), 409, 'The proposed content revision failed its integrity check.');
        abort_unless(in_array($contentType, ['entertainment', 'video', 'episode'], true), 404);
        $before = [];
        foreach (array_keys($changes) as $field) $before[$field] = $item->getRawOriginal($field);
        if (array_key_exists('name', $changes) && in_array($contentType, ['video', 'episode'], true)) {
            $changes['slug'] = Str::slug(trim($changes['name']));
        }
        $item->forceFill($actorId ? $changes + ['updated_by' => $actorId] : $changes)->saveQuietly();
        $after = [];
        foreach (array_keys($changes) as $field) $after[$field] = $item->getRawOriginal($field);

        return compact('before', 'after');
    }
}
