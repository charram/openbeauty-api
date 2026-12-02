<?php
namespace App\Http\Controllers\Api\V1\Admin;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ClinicContentController extends Controller
{
 private function authorizeClinic(Request $request, Clinic $clinic): void {
  $user = $request->user();
  abort_unless($user && ($user->isClinicAdmin() || $user->isSuperAdmin()),403);
  if (!$user->isSuperAdmin()) abort_unless($clinic->users()->where('users.id',$user->id)->wherePivot('is_active',true)->exists(),403);
 }
 private function data(Clinic $clinic): array {
  $data=$clinic->only(['id','name','description','phone','email','website','line_id','country','province','district','subdistrict','postcode','address','open_time','close_time','logo','cover_image','is_active','is_verified','content_version']);
  $data['content']=is_array($clinic->upload_content) ? $clinic->upload_content : json_decode($clinic->upload_content ?? '{}',true);
  return $data;
 }
 public function show(Request $request, Clinic $clinic) {
  $this->authorizeClinic($request,$clinic);
  return response()->json(['success'=>true,'data'=>['clinic'=>$this->data($clinic)]]);
 }
 public function save(Request $request, Clinic $clinic) {
  $this->authorizeClinic($request,$clinic);
  $validated=$request->validate([
   'payload'=>['required','json','max:200000'], 'version'=>['required','integer','min:0'],
   'logo'=>['sometimes','file','image','mimes:jpg,jpeg,png,webp','max:2048'],
   'cover'=>['sometimes','file','image','mimes:jpg,jpeg,png,webp','max:5120'],
   'gallery'=>['sometimes','array','max:20'], 'gallery.*'=>['file','image','mimes:jpg,jpeg,png,webp','max:5120'],
   'service_images'=>['sometimes','array','max:50'], 'service_images.*'=>['file','image','mimes:jpg,jpeg,png,webp','max:5120'],
  ]);
  $payload=json_decode($validated['payload'],true);
  validator(['payload'=>$payload],['payload'=>['required','array']])->validate();
  // Normalize service duration units.
  if (isset($payload['services']) && is_array($payload['services'])) {
   foreach ($payload['services'] as &$service) {
    if (!is_array($service)) continue;
    $duration = $service['duration'] ?? null;
    if (is_string($duration) && preg_match(
     '/^\s*([0-9]+)\s*(?:นาที|min(?:ute)?s?)?\s*$/iu',
     $duration,
     $matches
    )) {
     $service['duration'] = $matches[1];
    }
   }
   unset($service);
  }

  $fields=validator($payload['clinic'] ?? [],[
   'name'=>['required','string','max:255'], 'email'=>['nullable','email','max:255'],
   'phone'=>['nullable','string','max:30'],'website'=>['nullable','url:http,https','max:255'],
   'description'=>['nullable','string','max:10000'],'address'=>['nullable','string','max:5000'],
   'country'=>['nullable','string','max:255'],'province'=>['nullable','string','max:255'],
   'district'=>['nullable','string','max:255'],'subdistrict'=>['nullable','string','max:255'],
   'postcode'=>['nullable','string','max:10'],'line_id'=>['nullable','string','max:255'],
   'open_time'=>['nullable','date_format:H:i'],'close_time'=>['nullable','date_format:H:i'],
  ])->validate();
  abort_if(trim($fields['name'])==='',422,'Clinic name is required.');
  validator($payload,[
   'settings'=>['sometimes','array'],'branch'=>['sometimes','array'],
   'settings.name_en'=>['nullable','string','max:255'], 'branch.name'=>['nullable','string','max:255'],
   'branch.name_en'=>['nullable','string','max:255'], 'branch.address'=>['nullable','string','max:5000'],
   'branch.email'=>['nullable','email','max:255'], 'services.*.description'=>['nullable','string','max:10000'],
   'services.*.features'=>['sometimes','array','max:50'], 'services.*.features.*'=>['string','max:255'],
   'services'=>['sometimes','array','max:50'],
   'services.*.name'=>['required','string','max:255'],
   'services.*.price'=>['required','numeric','min:0'],
   'services.*.duration'=>['required','integer','min:1','max:1440'],
   'gallery'=>['sometimes','array','max:20'],
  ])->validate();
  // Content fields are explicitly selected; clients cannot publish or verify clinics.
  $content=array_intersect_key($payload,array_flip(['settings','branch','services','gallery']));
  $config=config('filesystems.disks.supabase');$config['bucket']='clinics';
  $config['url']='https://ihedlebsfmxyhxvobwtz.supabase.co/storage/v1/object/public/clinics';$config['throw']=true;
  $disk=Storage::build($config);$created=[];
  $store=function($file,$folder) use ($disk,$clinic,&$created) {
   $path=$disk->putFile($clinic->id.'/'.$folder,$file);
   if (!$path) throw new \RuntimeException('Image storage failed');
   $created[]=$path;return $disk->url($path);
  };
  try {
   $logo=$request->hasFile('logo') ? $store($request->file('logo'),'logo') : null;
   $cover=$request->hasFile('cover') ? $store($request->file('cover'),'cover') : null;
   $gallery=[];
   // Only retain URLs that were previously saved for this clinic.
   $previous=is_array($clinic->upload_content) ? $clinic->upload_content : json_decode($clinic->upload_content ?? '{}',true);
   foreach ($content['gallery'] ?? [] as $url) if (in_array($url,$previous['gallery'] ?? [],true)) $gallery[]=$url;
   foreach ($request->file('gallery',[]) as $file) $gallery[]=$store($file,'gallery');
   abort_if(count($gallery)>20,422,'Maximum 20 gallery images.');
   $content['gallery']=$gallery;
   foreach ($content['services'] ?? [] as $i=>$service) {
    $requestedImage=$service['image'] ?? null;
    unset($content['services'][$i]['image']);
    if ($request->hasFile('service_images.'.$i)) $content['services'][$i]['image']=$store($request->file('service_images.'.$i),'services');
    elseif ($requestedImage && in_array($requestedImage,array_column($previous['services'] ?? [],'image'),true)) $content['services'][$i]['image']=$requestedImage;
   }
   DB::transaction(function() use ($clinic,$fields,$content,$logo,$cover,$validated) {
    $row=Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();
    abort_if((int)$row->content_version !== (int)$validated['version'],409,'Clinic changed. Reload before saving.');
    foreach ($fields as $key=>$value) $row->{$key}=is_string($value) ? trim($value) : $value;
    if ($logo) $row->logo=$logo;if ($cover) $row->cover_image=$cover;
    $row->upload_content=json_encode($content,JSON_UNESCAPED_UNICODE);
    $row->content_version=(int)$row->content_version+1;$row->save();
   });
  } catch (\Throwable $e) {
   foreach ($created as $path) {try {$disk->delete($path);} catch (\Throwable $cleanup) {report($cleanup);}}
   throw $e;
  }
  return response()->json(['success'=>true,'data'=>['clinic'=>$this->data($clinic->fresh())]]);
 }
}
