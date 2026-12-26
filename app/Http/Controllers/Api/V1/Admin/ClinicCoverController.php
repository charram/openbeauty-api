<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ClinicCoverController extends Controller
{
    public function store(Request $request, Clinic $clinic)
    {
        $user = $request->user();

        abort_unless($user, 401);
        abort_unless(\App\Support\SuperAdminAccess::allows($user) || $user->isClinicAdmin(), 403);

        if (!\App\Support\SuperAdminAccess::allows($user)) {
            abort_unless(
                $clinic->users()
                    ->where('users.id', $user->id)
                    ->wherePivot('is_active', true)
                    ->exists(),
                403
            );
        }

        $request->validate([
            'cover' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $config = config('filesystems.disks.supabase');
        $config['bucket'] = 'clinics';
        $config['url'] = 'https://ihedlebsfmxyhxvobwtz.supabase.co/storage/v1/object/public/clinics';
        $config['throw'] = true;

        $disk = Storage::build($config);
        $path = null;

        try {
            $path = $disk->putFile(
                $clinic->id . '/cover',
                $request->file('cover')
            );

            if (!$path) {
                throw new \RuntimeException('Cover storage failed.');
            }

            $url = $disk->url($path);

            DB::transaction(function () use ($clinic, $url) {
                $record = Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();
                $record->cover_image = $url;
                $record->save();
            });
        } catch (\Throwable $e) {
            if ($path) {
                try {
                    $disk->delete($path);
                } catch (\Throwable $cleanupError) {
                    report($cleanupError);
                }
            }

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to save clinic cover.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'clinic_id' => $clinic->id,
                'cover_image' => $url,
            ],
        ]);
    }
}