<?php

namespace App\Http\Controllers;

use App\DTOs\HybridScheduleOverrideDto;
use App\DTOs\HybridScheduleOverrideFilterDto;
use App\Helpers\ResponseHelper;
use App\Http\Requests\HybridScheduleOverrideListRequest;
use App\Http\Requests\HybridScheduleOverrideRejectRequest;
use App\Http\Requests\HybridScheduleOverrideStoreRequest;
use App\Http\Resources\HybridScheduleOverrideResource;
use App\Http\Resources\PaginateResource;
use App\Models\HybridScheduleOverride;
use App\Services\Attendance\HybridScheduleOverrideService;
use App\Services\Attendance\HybridScheduleOverrideStateException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Middleware\PermissionMiddleware;

class HybridScheduleOverrideController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['attendance-menu']), only: ['index', 'approve', 'reject']),
        ];
    }

    public function __construct(private readonly HybridScheduleOverrideService $service) {}

    public function index(HybridScheduleOverrideListRequest $request): JsonResponse
    {
        $overrides = $this->service->list(HybridScheduleOverrideFilterDto::fromArray($request->validated()));

        return response()->json([
            'success' => true,
            'data' => PaginateResource::make($overrides, HybridScheduleOverrideResource::class),
        ]);
    }

    public function store(HybridScheduleOverrideStoreRequest $request): JsonResponse
    {
        $profile = $request->user()->staffMemberProfile;

        if (! $profile) {
            return ResponseHelper::jsonResponse(false, 'Profile not found.', null, 404);
        }

        try {
            $override = $this->service->create($profile, HybridScheduleOverrideDto::fromArray($request->validated()));

            return ResponseHelper::jsonResponse(true, 'Permintaan override berhasil dikirim.', new HybridScheduleOverrideResource($override), 201);
        } catch (\Throwable $e) {
            Log::error('HybridScheduleOverrideController store error: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return ResponseHelper::jsonResponse(false, 'Internal Server Error', null, 500);
        }
    }

    public function approve(Request $request, HybridScheduleOverride $hybridScheduleOverride): JsonResponse
    {
        try {
            $override = $this->service->approve($hybridScheduleOverride, $request->user()->staffMemberProfile);

            return ResponseHelper::jsonResponse(true, 'Permintaan override disetujui.', new HybridScheduleOverrideResource($override));
        } catch (AuthorizationException $e) {
            return ResponseHelper::jsonResponse(false, 'Forbidden.', null, 403);
        } catch (HybridScheduleOverrideStateException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            Log::error('HybridScheduleOverrideController approve error: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return ResponseHelper::jsonResponse(false, 'Internal Server Error', null, 500);
        }
    }

    public function reject(HybridScheduleOverrideRejectRequest $request, HybridScheduleOverride $hybridScheduleOverride): JsonResponse
    {
        try {
            $override = $this->service->reject($hybridScheduleOverride, $request->validated('review_notes'));

            return ResponseHelper::jsonResponse(true, 'Permintaan override ditolak.', new HybridScheduleOverrideResource($override));
        } catch (AuthorizationException $e) {
            return ResponseHelper::jsonResponse(false, 'Forbidden.', null, 403);
        } catch (HybridScheduleOverrideStateException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            Log::error('HybridScheduleOverrideController reject error: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return ResponseHelper::jsonResponse(false, 'Internal Server Error', null, 500);
        }
    }
}
