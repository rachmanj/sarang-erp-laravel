<?php

namespace App\Http\Controllers;

use App\Models\CompanyEntity;
use App\Services\DashboardDataService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardDataService $dashboardDataService
    ) {}

    public function index(Request $request)
    {
        $selectedEntityId = null;
        if ($request->filled('entity_id')) {
            $entityId = (int) $request->input('entity_id');
            $isValid = CompanyEntity::query()
                ->whereKey($entityId)
                ->where('is_active', true)
                ->exists();
            if ($isValid) {
                $selectedEntityId = $entityId;
            }
        }

        $dashboardData = $this->dashboardDataService->getDashboardData(
            $request->boolean('refresh'),
            $selectedEntityId
        );

        $companyEntities = CompanyEntity::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        return view('dashboard', compact('dashboardData', 'companyEntities', 'selectedEntityId'));
    }
}
