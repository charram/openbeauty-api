<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\ClinicPresentation;
use App\Support\ClinicCatalogModeration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ClinicContentController extends Controller
{
    private function authorizeClinic(Request $request, Clinic $clinic): void
    {
        $user = $request->user();
        abort_unless($user && ($user->isClinicAdmin() || \App\Support\SuperAdminAccess::allows($user)), 403);
        if (!\App\Support\SuperAdminAccess::allows($user)) {
            abort_unless($clinic->users()->where('users.id', $user->id)
                ->wherePivot('is_active', true)->exists(), 403);
        }
    }

    private function content(Clinic $clinic): array
    {
        $raw = $clinic->upload_content;
        return is_array($raw) ? $raw : (json_decode($raw ?? '{}', true) ?: []);
    }

    private function response(Request $request, Clinic $clinic)
    {
        $data = $clinic->only(['id','name','description','phone','email','website','line_id',
            'country','province','district','subdistrict','postcode','address','open_time',
            'close_time','logo','cover_image','is_active','is_verified','content_version']);
        $data['content'] = $this->content($clinic);
        return response()->json(['success'=>true,'data'=>['clinic'=>$data,
            'can_publish' => (bool) \App\Support\SuperAdminAccess::allows($request->user())]]);
    }

    public function show(Request $request, Clinic $clinic)
    {
        $this->authorizeClinic($request, $clinic);
        return $this->response($request, $clinic);
    }

    public function publish(Request $request, Clinic $clinic)
    {
        abort_unless(\App\Support\SuperAdminAccess::allows($request->user()), 403);
        $data = $request->validate(['is_active'=>['required','boolean'], 'version'=>['required','integer','min:0']]);
        DB::transaction(function () use ($clinic, $data) {
            $row = Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();
            abort_if((int) $row->content_version !== (int) $data['version'],409,'Reload before publishing.');
            $row->is_active = $data['is_active'];
            $row->content_version = (int) $row->content_version + 1;
            $row->save();
        });
        return $this->response($request, $clinic->fresh());
    }

    public function save(Request $request, Clinic $clinic)
    {
        $this->authorizeClinic($request, $clinic);
        $validated = $request->validate([
            'payload'=>['required','json','max:500000'], 'version'=>['required','integer','min:0'],
            'logo'=>['sometimes','file','image','mimes:jpg,jpeg,png,webp','max:2048'],
            'cover'=>['sometimes','file','image','mimes:jpg,jpeg,png,webp','max:5120'],
            'gallery'=>['sometimes','array','max:20'],
            'gallery.*'=>['file','image','mimes:jpg,jpeg,png,webp','max:5120'],
            'service_images'=>['sometimes','array','max:50'],
            'service_images.*'=>['file','image','mimes:jpg,jpeg,png,webp','max:5120'],
            'presentation_files'=>['sometimes','array','max:100'],
        ]);
        $payload = json_decode($validated['payload'], true);
        validator(['payload'=>$payload], ['payload'=>['required','array']])->validate();
        // Keep accepting old clients that entered a minute suffix.
        foreach (is_array($payload['services'] ?? null) ? $payload['services'] : [] as $i => $service) {
            if (!is_array($service)) continue;
            $duration = $service['duration'] ?? null;
            if (is_string($duration) && preg_match('/^\s*([0-9]+)\s*(?:นาที|min(?:ute)?s?)?\s*$/iu', $duration, $matches)) {
                $payload['services'][$i]['duration'] = $matches[1];
            }
        }
        $fields = validator($payload['clinic'] ?? [], [
            'name'=>['required','string','max:255'], 'email'=>['nullable','email','max:255'],
            'phone'=>['nullable','string','max:30'], 'website'=>['nullable','url:http,https','max:255'],
            'description'=>['nullable','string','max:10000'], 'address'=>['nullable','string','max:5000'],
            'country'=>['nullable','string','max:255'], 'province'=>['nullable','string','max:255'],
            'district'=>['nullable','string','max:255'], 'subdistrict'=>['nullable','string','max:255'],
            'postcode'=>['nullable','string','max:10'], 'line_id'=>['nullable','string','max:255'],
            'open_time'=>['nullable','date_format:H:i'], 'close_time'=>['nullable','date_format:H:i'],
        ])->validate();
        abort_if(trim($fields['name']) === '',422,'Clinic name is required.');
        $metadata = validator($payload, [
            'settings'=>['sometimes','array'], 'settings.name_en'=>['nullable','string','max:255'],
            'settings.business_type'=>['nullable','string','max:180'],
            'branch'=>['sometimes','array'], 'branch.name'=>['nullable','string','max:255'],
            'branch.name_en'=>['nullable','string','max:255'], 'branch.address'=>['nullable','string','max:5000'],
            'branch.email'=>['nullable','email','max:255'],
            'services'=>['sometimes','array','max:50'],
            'services.*.id'=>['sometimes','string','max:100','distinct'],
            'services.*'=>['array'],
            'services.*.name_en'=>['nullable','string','max:255'],
            'services.*.category'=>['nullable','string','max:255'],
            'services.*.image'=>['nullable','string','max:2000'],
            'services.*.name'=>['required','string','max:255'],
            'services.*.price'=>['required','numeric','min:0'],
            'services.*.normal_price'=>['nullable','numeric','min:0','gte:services.*.price'],
            'services.*.duration'=>['required','integer','min:1','max:1440'],
            'services.*.description'=>['nullable','string','max:10000'],
            'services.*.terms'=>['nullable','string','max:5000'],
            'services.*.features'=>['sometimes','array','max:50'], 'services.*.features.*'=>['string','max:255'],
            'gallery'=>['sometimes','array','max:20'], 'gallery.*'=>['string','max:2000'],
            'presentation'=>['sometimes','array'],
            'remove_logo'=>['sometimes','boolean'], 'remove_cover'=>['sometimes','boolean'],
        ])->validate();
        $previous = $this->content($clinic);
        $content = array_intersect_key($payload,array_flip(['settings','branch','services','gallery']));
        foreach ($content['services'] ?? [] as $i => $service) {
            $content['services'][$i]['id'] = $service['id'] ?? 'legacy-'.$clinic->id.'-'.$i;
        }
        // An older client that omitted presentation must not wipe the newer content.
        $presentation = array_key_exists('presentation',$payload)
            ? ClinicPresentation::validate($payload['presentation'],$content['services'] ?? [])
            : ($previous['presentation'] ?? []);
        $fileRules = [];
        $allowedFiles = ['branch_logo','map_image','video'];
        foreach (['promotions'=>'promo_', 'packages'=>'package_'] as $kind=>$prefix) {
            foreach ($presentation[$kind] ?? [] as $entry) {
                $allowedFiles[] = $prefix.$entry['id'];
                foreach ($entry['gallery'] ?? [] as $token) {
                    if (preg_match('/^new:([0-9]{1,2})$/',$token,$m)) $allowedFiles[]=$prefix.$entry['id'].'_g'.$m[1];
                }
            }
        }
        foreach ($request->file('presentation_files',[]) as $key=>$file) {
            if (!in_array($key,$allowedFiles,true)) throw ValidationException::withMessages(['presentation_files'=>'Unsupported media key.']);
            $fileRules['presentation_files.'.$key] = $key === 'video'
                ? ['file','mimetypes:video/mp4','max:51200']
                : ['file','image','mimes:jpg,jpeg,png,webp','max:'.($key === 'branch_logo' ? 2048 : 5120)];
        }
        $request->validate($fileRules);
        // Check optimistic version before expensive uploads, then recheck under the row lock.
        abort_if((int) $clinic->content_version !== (int) $validated['version'],409,'Clinic changed. Reload before saving.');
        $config = config('filesystems.disks.supabase');
        $config['bucket'] = 'clinics';
        $config['url'] = 'https://ihedlebsfmxyhxvobwtz.supabase.co/storage/v1/object/public/clinics';
        $config['throw'] = true;
        $disk = Storage::build($config);
        $created = [];
        $store = function ($file, $folder) use ($disk, $clinic, &$created) {
            $path = $disk->putFile($clinic->id.'/'.$folder, $file);
            if (!$path) throw new \RuntimeException('Image storage failed.');
            $created[] = $path;
            return $disk->url($path);
        };
        try {
            $logo = $request->hasFile('logo') ? $store($request->file('logo'),'logo') : null;
            $cover = $request->hasFile('cover') ? $store($request->file('cover'),'cover') : null;
            $gallery = [];
            foreach ($content['gallery'] ?? [] as $url) {
                if (in_array($url,$previous['gallery'] ?? [],true)) $gallery[$url] = $url;
            }
            foreach ($request->file('gallery',[]) as $i=>$file) $gallery['new:'.$i] = $store($file,'gallery');
            abort_if(count($gallery)>20,422,'Maximum 20 gallery images.');
            $order = array_key_exists('presentation',$payload) ? ($presentation['gallery_order'] ?? array_keys($gallery)) : array_keys($gallery);
            if (count($order) !== count($gallery) || count(array_unique($order)) !== count($gallery) || array_diff($order,array_keys($gallery))) {
                throw ValidationException::withMessages(['presentation.gallery_order'=>'Reload the gallery order before saving.']);
            }
            $captions = [];
            foreach ($order as $key) $captions[$gallery[$key]] = $presentation['gallery_captions'][$key] ?? '';
            $content['gallery'] = array_map(fn ($key) => $gallery[$key],$order);
            $presentation['gallery_order'] = $content['gallery'];
            $presentation['gallery_captions'] = $captions;
            foreach ($content['services'] ?? [] as $i=>$service) {
                $image = $service['image'] ?? null;
                unset($content['services'][$i]['image']);
                if ($request->hasFile('service_images.'.$i)) $content['services'][$i]['image'] = $store($request->file('service_images.'.$i),'services');
                elseif ($image && in_array($image,array_column($previous['services'] ?? [],'image'),true)) $content['services'][$i]['image'] = $image;
            }
            $oldPresentation = $previous['presentation'] ?? [];
            foreach (['branch_logo','map_image','video'] as $key) {
                $old = $oldPresentation[$key] ?? null;
                $requested = $presentation[$key] ?? null;
                $presentation[$key] = $request->hasFile('presentation_files.'.$key)
                    ? $store($request->file('presentation_files.'.$key),$key)
                    : ($requested && $requested === $old ? $old : null);
            }
            foreach (['promotions'=>'promo_', 'packages'=>'package_'] as $kind=>$prefix) {
                $oldRows = array_column($oldPresentation[$kind] ?? [],null,'id');
                foreach ($presentation[$kind] ?? [] as $i=>$entry) {
                    $key = $prefix.$entry['id'];
                    $old = $oldRows[$entry['id']]['image'] ?? null;
                    $gallery=[];
                    $oldGallery=array_merge($oldRows[$entry['id']]['gallery'] ?? [],$old?[$old]:[]);
                    foreach ($entry['gallery'] ?? [] as $token) {
                        if (preg_match('/^new:([0-9]{1,2})$/',$token,$m) && $request->hasFile('presentation_files.'.$key.'_g'.$m[1])) {
                            $gallery[]=$store($request->file('presentation_files.'.$key.'_g'.$m[1]),$kind);
                        } elseif (in_array($token,$oldGallery,true)) $gallery[]=$token;
                        else throw ValidationException::withMessages(['presentation.'.$kind.'.'.$i.'.gallery'=>'Missing or unsupported package image. Reload before saving.']);
                    }
                    $presentation[$kind][$i]['gallery']=$gallery;

                    $presentation[$kind][$i]['image'] = $request->hasFile('presentation_files.'.$key)
                        ? $store($request->file('presentation_files.'.$key),$kind)
                        : (($entry['image'] ?? null) === $old ? $old : (in_array($entry['image'] ?? null,$gallery,true)?$entry['image']:($gallery[0] ?? null)));
                }
            }
            $content['presentation'] = $presentation;
            DB::transaction(function () use ($clinic,$fields,$content,$logo,$cover,$validated,$metadata) {
                $row = Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();
                abort_if((int) $row->content_version !== (int) $validated['version'],409,'Clinic changed. Reload before saving.');
                $previous = $this->content($row);
                if (Schema::hasTable('clinic_reference_options')) {
                    foreach ([
                        'country' => ['clinic.country', $fields['country'] ?? null, $row->country],
                        'clinic_type' => ['settings.business_type', $content['settings']['business_type'] ?? null,
                            $previous['settings']['business_type'] ?? null],
                    ] as $kind => [$key, $selected, $current]) {
                        if ($selected === null || trim($selected) === $current) continue;
                        if (DB::table('clinic_reference_options')->where('kind', $kind)
                            ->where('value', trim($selected))->where('is_active', false)->exists()) {
                            throw ValidationException::withMessages([$key => 'clinic_reference_inactive']);
                        }
                    }
                }
                foreach ($fields as $key=>$value) $row->{$key} = is_string($value) ? trim($value) : $value;
                if ($metadata['remove_logo'] ?? false) $row->logo = null;
                if ($metadata['remove_cover'] ?? false) $row->cover_image = null;
                if ($logo) $row->logo = $logo;
                if ($cover) $row->cover_image = $cover;
                $moderated = ClinicCatalogModeration::prepare($content, $previous);
                $row->upload_content = json_encode($moderated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $row->content_version = (int) $row->content_version+1;
                $row->save();
            });
        } catch (\Throwable $e) {
            foreach ($created as $path) {
                try { $disk->delete($path); } catch (\Throwable $cleanup) { report($cleanup); }
            }
            throw $e;
        }
        return $this->response($request,$clinic->fresh());
    }
}
