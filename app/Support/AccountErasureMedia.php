<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Only canonical, server-stored paths in an explicit avatar namespace are eligible. */
final class AccountErasureMedia
{
    public function avatar(object $user): array
    {
        $path = $user->avatar_path ?? null;
        if ($path === null || $path === '') return ['blockers' => [], 'targets' => []];
        if (!is_string($path) || strlen($path) > 512 || str_contains($path, '%')
            || str_contains($path, '\\') || str_contains($path, ':') || str_contains($path, '..')
            || preg_match('/[\x00-\x20\x7f]/', $path)) {
            return ['blockers' => ['unrecognized_avatar_path'], 'targets' => []];
        }
        $disk = null;
        if (OwnedMediaPath::allows($path, 'supabase-avatars/'.(int) $user->id)) $disk = 'supabase';
        elseif (OwnedMediaPath::allows($path, 'avatars/'.(int) $user->id)
            || OwnedMediaPath::allows($path, 'avatars')) $disk = 'public';
        if ($disk === null || preg_match('/\.(?:jpe?g|png|webp)$/iD', $path) !== 1) {
            return ['blockers' => ['unrecognized_avatar_path'], 'targets' => []];
        }
        // The authoritative user pointer plus the whitelist proves old flat
        // avatars too; a filename or phone/email match is never an owner lookup.
        $owners=DB::table('users')->where('id','<>',$user->id);
        if ($disk === 'public') $owners->whereRaw('lower(avatar_path) = ?', [strtolower($path)]);
        else $owners->where('avatar_path',$path);
        if ($owners->exists()) {
            return ['blockers' => ['shared_avatar_path'], 'targets' => []];
        }
        return ['blockers' => [], 'targets' => [['kind' => 'avatar', 'disk' => $disk, 'path' => $path]]];
    }

    public function deleteAvatar(object $user, array $target): void
    {
        $fresh = DB::table('users')->where('id', $user->id)->first();
        abort_unless($fresh && ($fresh->avatar_path ?? null) === ($target['path'] ?? null), 409, 'avatar_ownership_changed');
        $user = $fresh;
        $current = $this->avatar($user);
        abort_unless($current['blockers'] === [] && $current['targets'] === [$target], 409, 'avatar_ownership_changed');
        $diskName = $target['disk'];
        $path = $target['path'];
        if ($diskName === 'public') {
            abort_unless(config('filesystems.disks.public.driver') === 'local', 409, 'unsupported_legacy_avatar_disk');
            $root = realpath((string) config('filesystems.disks.public.root'));
            abort_unless(is_string($root) && is_dir($root), 503, 'legacy_avatar_storage_unavailable');
            $segments = explode('/', $path);
            $cursor = $root;
            foreach ($segments as $segment) {
                $cursor .= DIRECTORY_SEPARATOR.$segment;
                abort_if(is_link($cursor), 409, 'avatar_symlink_not_owned');
            }
            if (file_exists($cursor)) {
                $resolved = realpath($cursor);
                abort_unless(is_string($resolved) && is_file($resolved)
                    && str_starts_with($resolved, $root.DIRECTORY_SEPARATOR), 409, 'avatar_path_outside_storage');
            }
        } else {
            abort_unless($diskName === 'supabase' && config('filesystems.disks.supabase.driver') === 's3'
                && parse_url((string) config('filesystems.disks.supabase.endpoint'), PHP_URL_SCHEME) === 'https',
                503, 'avatar_storage_unavailable');
        }
        $disk = Storage::disk($diskName);
        if ($disk->exists($path)) abort_unless($disk->delete($path), 502, 'avatar_deletion_not_confirmed');
        abort_if($disk->exists($path), 502, 'avatar_deletion_not_confirmed');
    }
}
