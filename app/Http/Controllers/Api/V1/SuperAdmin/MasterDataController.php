<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\PlatformActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class MasterDataController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = DB::table('service_categories')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'slug', 'name', 'is_active', 'sort_order'])
            ->map(static fn ($row) => [...(array) $row, 'is_active' => (bool) $row->is_active]);
        $countries = DB::table('clinics')->whereNotNull('country')->where('country', '<>', '')
            ->distinct()->orderBy('country')->pluck('country');

        return $this->response([
            'categories' => $categories, 'clinic_countries' => $countries,
            'references' => $this->references(),
            'references_ready' => Schema::hasTable('clinic_reference_options'),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $input = $request->validate([
            'slug' => ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::notIn(['all', 'popular'])],
            'name' => ['required', 'string', 'max:180'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'between:0,10000'],
        ]);
        DB::transaction(function () use ($input, $request) {
            $now = now();
            DB::table('service_categories')->upsert(
                [[...$input, 'created_at' => $now, 'updated_at' => $now]],
                ['slug'],
                ['name', 'is_active', 'sort_order', 'updated_at']
            );
            $id = DB::table('service_categories')->where('slug', $input['slug'])->value('id');
            PlatformActivity::record((int) $request->user()->id, (int) $id, 'service_category.saved');
        }, 3);
        return $this->index();
    }

    public function saveReference(Request $request, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, ['country', 'clinic_type'], true), 404);
        abort_unless(Schema::hasTable('clinic_reference_options'), 503, 'clinic_reference_options_not_ready');
        $input = $request->validate([
            'slug' => ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'name' => ['required', 'string', 'max:180'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'between:0,10000'],
        ]);
        DB::transaction(function () use ($request, $input, $kind) {
            $table = DB::table('clinic_reference_options');
            $id = (clone $table)->where('kind', $kind)->where('slug', $input['slug'])->value('id');
            if ($id === null) {
                abort_if((clone $table)->where('kind', $kind)->where('value', $input['name'])->exists(),
                    422, 'clinic_reference_value_exists');
            }
            $table->upsert(
                [[...$input, 'kind' => $kind, 'value' => $input['name']]],
                ['kind', 'slug'],
                ['name', 'is_active', 'sort_order'],
            );
            $id ??= DB::table('clinic_reference_options')->where('kind', $kind)
                ->where('slug', $input['slug'])->value('id');
            PlatformActivity::record((int) $request->user()->id, (int) $id, $kind.'.saved');
        }, 3);
        return $this->index();
    }

    public function publicReferences(): JsonResponse
    {
        abort_unless(Schema::hasTable('clinic_reference_options'), 503, 'clinic_reference_options_not_ready');
        return $this->response(['references' => $this->references(true)]);
    }

    private function references(bool $onlyActive = false): array
    {
        if (!Schema::hasTable('clinic_reference_options')) return [];
        return DB::table('clinic_reference_options')
            ->when($onlyActive, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('id')
            ->get(['kind', 'slug', 'name', 'value', 'is_active', 'sort_order'])
            ->map(static fn ($row) => [...(array) $row, 'is_active' => (bool) $row->is_active])
            ->all();
    }

    public function publicIndex(): JsonResponse
    {
        $rows = DB::table('service_categories')->orderBy('sort_order')->orderBy('id')
            ->get(['slug', 'name', 'is_active'])
            ->map(static fn ($row) => [...(array) $row, 'is_active' => (bool) $row->is_active]);
        return $this->response(['categories' => $rows]);
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
