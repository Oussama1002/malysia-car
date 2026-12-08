<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Branches\StoreBranchRequest;
use App\Http\Resources\BranchResource;
use App\Http\Responses\ApiResponse;
use App\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BranchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Branch::query()->withCount('users');
        if ($s = $request->query('search')) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('city', 'like', "%{$s}%"));
        }
        if ($request->has('is_active')) {
            $q->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }
        $all = $q->orderBy('name')->get();

        return ApiResponse::success(BranchResource::collection($all)->resolve($request));
    }

    public function show(Branch $branch, Request $request): JsonResponse
    {
        $branch->loadCount('users');
        $base = (new BranchResource($branch))->resolve($request);

        // Payload complet pour les écrans de détail (web + mobile) : liste des
        // utilisateurs rattachés (via users.branch_id ou la pivot user_branches)
        // + liste des véhicules affectés. Le JSON reste raisonnable car un
        // comptoir n'a jamais des milliers d'agents.
        $users = \App\Models\User::query()
            ->where(function ($q) use ($branch) {
                $q->where('branch_id', $branch->id);
                if (\Illuminate\Support\Facades\Schema::hasTable('user_branches')) {
                    $q->orWhereHas('branches', fn ($b) => $b->where('branches.id', $branch->id));
                }
            })
            ->with('roles')
            ->orderBy('email')
            ->get(['id', 'first_name', 'last_name', 'email', 'phone', 'status', 'last_login_at'])
            ->map(fn ($u) => [
                'id' => $u->id,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'email' => $u->email,
                'phone' => $u->phone,
                'status' => $u->status,
                'role' => optional($u->roles->first())->code,
                'last_login_at' => optional($u->last_login_at)->toAtomString(),
            ])
            ->values()
            ->all();

        $vehicles = \App\Models\Vehicle::query()
            ->where('branch_id', $branch->id)
            ->with(['brand:id,name', 'model:id,name'])
            ->orderBy('registration_number')
            ->get(['id', 'registration_number', 'brand_id', 'model_id', 'status', 'availability_status', 'mileage_current'])
            ->map(fn ($v) => [
                'id' => $v->id,
                'registration_number' => $v->registration_number,
                'brand' => optional($v->brand)->name,
                'model' => optional($v->model)->name,
                'status' => $v->status,
                'availability_status' => $v->availability_status,
                'mileage_current' => $v->mileage_current,
            ])
            ->values()
            ->all();

        return ApiResponse::success(array_merge($base, [
            'users' => $users,
            'users_count' => count($users),
            'vehicles' => $vehicles,
            'vehicles_count' => count($vehicles),
        ]));
    }

    public function store(StoreBranchRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['is_active'] = $data['is_active'] ?? true;
        $branch = Branch::create($data);

        return ApiResponse::success((new BranchResource($branch))->resolve($request), null, null, 201);
    }

    public function update(StoreBranchRequest $request, Branch $branch): JsonResponse
    {
        $branch->fill($request->validated())->save();

        return ApiResponse::success((new BranchResource($branch))->resolve($request));
    }

    public function destroy(Branch $branch): JsonResponse
    {
        $branch->delete();

        return ApiResponse::message('Branch deleted', 200);
    }

    public function contractThemes(): JsonResponse
    {
        return ApiResponse::success(
            app(\App\Services\ContractThemeResolver::class)->catalog()
        );
    }

    public function resolveMapUrl(Request $request): JsonResponse
    {
        $url = $request->input('url', '');
        if (! $url || ! preg_match('#^https?://(maps\.app\.goo\.gl|goo\.gl|g\.co)/#', $url)) {
            return ApiResponse::error('URL invalide', 422);
        }

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_NOBODY => false,
                CURLOPT_USERAGENT => 'Mozilla/5.0',
            ]);
            curl_exec($ch);
            $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            curl_close($ch);

            $lat = null;
            $lng = null;
            if (preg_match('/@(-?\d+\.?\d*),(-?\d+\.?\d*)/', $finalUrl, $m)) {
                $lat = (float) $m[1];
                $lng = (float) $m[2];
            } elseif (preg_match('/[?&](?:q|query|ll)=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $finalUrl, $m)) {
                $lat = (float) $m[1];
                $lng = (float) $m[2];
            }

            $address = null;
            if (preg_match('#/place/([^/@]+)/@#', $finalUrl, $pm)) {
                $address = urldecode(str_replace('+', ' ', $pm[1]));
            }

            return ApiResponse::success([
                'resolved_url' => $finalUrl,
                'latitude' => $lat,
                'longitude' => $lng,
                'address' => $address,
            ]);
        } catch (\Throwable) {
            return ApiResponse::error('Impossible de résoudre le lien', 422);
        }
    }
}
