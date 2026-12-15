<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Order;
use App\Models\OrderProposal;
use App\Services\PermissionService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request, PermissionService $permissions)
    {
        $user = $request->user();
        if (! $permissions->can($user, 'analytics')) {
            return response()->view('errors.403', [
                'message' => 'У вас немає доступу до сторінки аналітики. Зверніться до адміністратора для отримання відповідного рівня доступу.',
            ], 403);
        }

        $canViewProposalsAnalytics = $permissions->canViewProposalAnalytics($user);
        $canViewOrdersAnalytics = $permissions->canViewOrderAnalytics($user);
        $requestedTab = (string) $request->query('tab', '');
        if (! in_array($requestedTab, ['proposals', 'orders'], true)) {
            $requestedTab = '';
        }

        if (! $canViewProposalsAnalytics && ! $canViewOrdersAnalytics) {
            return view('dashboard-empty', [
                'activeTab' => null,
                'dashboardPermissions' => [
                    'show_proposals_tab' => false,
                    'show_orders_tab' => false,
                ],
            ]);
        }

        $activeTab = $requestedTab !== ''
            ? $requestedTab
            : ($canViewOrdersAnalytics ? 'orders' : 'proposals');

        if ($activeTab === 'orders') {
            abort_unless($canViewOrdersAnalytics, 403, 'У вас немає доступу до аналітики замовлень.');

            return $this->ordersAnalytics($request, $permissions);
        }

        abort_unless($canViewProposalsAnalytics, 403, 'У вас немає доступу до аналітики заявок.');

        $timezone = 'Europe/Kiev';
        $now = now($timezone);

        $period = (string) $request->query('period', 'ytd');
        if (! in_array($period, ['all', 'ytd', 'qtd', 'last_90_days', 'last_180_days', 'mtd', 'wtd', 'custom'], true)) {
            $period = 'ytd';
        }

        $from = null;
        $to = null;
        $periodError = null;

        if ($period !== 'all') {
            if ($period === 'ytd') {
                $from = $now->copy()->startOfYear()->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'qtd') {
                $from = $now->copy()->startOfQuarter()->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'last_90_days') {
                $from = $now->copy()->subDays(89)->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'last_180_days') {
                $from = $now->copy()->subDays(179)->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'wtd') {
                $from = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'custom') {
                $fromInput = trim((string) $request->query('from', ''));
                $toInput = trim((string) $request->query('to', ''));

                if ($fromInput !== '' && $toInput !== '') {
                    try {
                        $from = Carbon::createFromFormat('Y-m-d', $fromInput, $timezone)->startOfDay();
                        $to = Carbon::createFromFormat('Y-m-d', $toInput, $timezone)->endOfDay();
                    } catch (\Throwable) {
                        $periodError = 'Некоректно вказано період. Вкажіть дати у форматі РРРР-ММ-ДД.';
                    }
                } else {
                    $periodError = 'Для кастомного періоду потрібно вказати обидві дати: "Від" і "До".';
                }

                if ($from && $to && $from->gt($to)) {
                    $periodError = 'Дата "Від" не може бути пізніше дати "До".';
                }

                if ($periodError) {
                    $period = 'ytd';
                    $from = $now->copy()->startOfYear()->startOfDay();
                    $to = $now->copy()->endOfDay();
                    $periodError .= ' Кастомний період не застосовано. Показано дані з початку поточного року.';
                }
            } else {
                $from = $now->copy()->startOfMonth()->startOfDay();
                $to = $now->copy()->endOfDay();
            }
        }

        $selectedClientIds = collect((array) $request->query('client_id', []))
            ->filter(static fn ($value) => is_numeric($value))
            ->map(static fn ($value) => (int) $value)
            ->unique()
            ->values()
            ->all();

        $clientQuery = Client::query()->orderBy('name');
        if ($permissions->ordersListScope($user) === 'own') {
            $availableClientIds = [];
            $availableClientNames = [];

            OrderProposal::query()
                ->whereNull('deleted_date')
                ->where(function ($query): void {
                    $query->whereNull('is_autosaved')->orWhere('is_autosaved', false);
                })
                ->where('user_id', $user?->id)
                ->get(['client_name', 'payload'])
                ->each(function (OrderProposal $proposal) use (&$availableClientIds, &$availableClientNames) {
                    $payload = is_array($proposal->payload ?? null) ? $proposal->payload : [];

                    $clientId = Arr::get($payload, 'client_id');
                    if (is_numeric($clientId)) {
                        $availableClientIds[] = (int) $clientId;
                    }

                    $clientName = trim((string) (Arr::get($payload, 'client_name', '') ?: ($proposal->client_name ?? '')));
                    if ($clientName !== '') {
                        $availableClientNames[mb_strtolower($clientName, 'UTF-8')] = true;
                    }
                });

            $availableClientIds = array_values(array_unique($availableClientIds));
            $availableClientNames = array_keys($availableClientNames);

            if (empty($availableClientIds) && empty($availableClientNames)) {
                $clientQuery->whereRaw('1 = 0');
            } else {
                $clientQuery->where(function ($query) use ($availableClientIds, $availableClientNames) {
                    if (! empty($availableClientIds)) {
                        $query->whereIn('id', $availableClientIds);
                    }

                    if (! empty($availableClientNames)) {
                        $method = empty($availableClientIds) ? 'whereIn' : 'orWhereIn';
                        $query->{$method}(DB::raw('LOWER(TRIM(name))'), $availableClientNames);
                    }
                });
            }
        }

        $clients = $clientQuery->get(['id', 'name']);

        $clientsById = $clients->keyBy('id');
        $clientIdByName = [];
        foreach ($clients as $client) {
            $normalized = mb_strtolower(trim((string) $client->name), 'UTF-8');
            if ($normalized !== '' && ! array_key_exists($normalized, $clientIdByName)) {
                $clientIdByName[$normalized] = (int) $client->id;
            }
        }

        $query = OrderProposal::query()
            ->with('user:id,name')
            ->whereNull('deleted_date')
            ->where(function ($query): void {
                $query->whereNull('is_autosaved')->orWhere('is_autosaved', false);
            });

        if ($permissions->ordersListScope($user) === 'own') {
            $query->where('user_id', $user?->id);
        }

        if ($from && $to) {
            $fromUtc = $from->copy()->utc();
            $toUtc = $to->copy()->utc();

            $query->where(function ($outer) use ($fromUtc, $toUtc) {
                $outer
                    ->where(function ($q) use ($fromUtc, $toUtc) {
                        $q->where('corrections_count', '>', 0)
                            ->whereBetween('updated_at', [$fromUtc, $toUtc]);
                    })
                    ->orWhere(function ($q) use ($fromUtc, $toUtc) {
                        $q->where(function ($inner) {
                            $inner->whereNull('corrections_count')->orWhere('corrections_count', '<=', 0);
                        })->whereBetween('created_at', [$fromUtc, $toUtc]);
                    });
            });
        }

        $proposals = $query->get();

        $rows = [];
        foreach ($proposals as $proposal) {
            $payload = is_array($proposal->payload ?? null) ? $proposal->payload : [];
            $summary = Arr::get($payload, 'summary', []);
            $summary = is_array($summary) ? $summary : [];

            $stateClientId = Arr::get($payload, 'client_id');
            $stateClientId = is_numeric($stateClientId) ? (int) $stateClientId : null;

            $fallbackName = trim((string) (Arr::get($payload, 'client_name', '') ?: ($proposal->client_name ?? '')));
            $normalizedFallbackName = mb_strtolower($fallbackName, 'UTF-8');

            $resolvedClientId = $stateClientId;
            if (! $resolvedClientId && $normalizedFallbackName !== '' && isset($clientIdByName[$normalizedFallbackName])) {
                $resolvedClientId = $clientIdByName[$normalizedFallbackName];
            }

            if (! empty($selectedClientIds) && ! in_array($resolvedClientId, $selectedClientIds, true)) {
                continue;
            }

            $resolvedClientName = $resolvedClientId && $clientsById->has($resolvedClientId)
                ? (string) $clientsById->get($resolvedClientId)->name
                : $fallbackName;

            $correctionsCount = (int) ($proposal->corrections_count ?? 0);
            $workingDate = $correctionsCount > 0
                ? optional($proposal->updated_at)
                : optional($proposal->created_at);
            $workingDateKyiv = $workingDate ? $workingDate->copy()->timezone($timezone) : null;

            $orderTotal = (float) ($proposal->total_cost ?? Arr::get($summary, 'order_total', 0));
            $orderTotalBeforeMinimum = (float) Arr::get($summary, 'order_total_before_minimum', $orderTotal);
            $summaryPurchaseCost = Arr::get($summary, 'calculated_purchase_cost');
            $summaryPurchaseCost = is_numeric($summaryPurchaseCost) ? (float) $summaryPurchaseCost : null;

            $minimumOrderApplied = $this->toBool(Arr::get($summary, 'minimum_order_applied', false));
            $minimumProductsApplied = $this->toBool(Arr::get($summary, 'minimum_products_applied', false));
            $hasWarnings = $this->toBool(Arr::get($summary, 'has_warnings', false));

            $products = Arr::get($payload, 'products', []);
            $products = is_array($products) ? $products : [];

            $productsCostSum = 0.0;
            $productsPurchaseCostSum = 0.0;
            $servicesCostSum = 0.0;
            $servicesPurchaseCostSum = 0.0;
            $productTypeStats = [];
            $materialStats = [];
            $serviceStats = [];

            foreach ($products as $product) {
                if (! is_array($product)) {
                    continue;
                }

                $positionsCost = (float) ($product['positions_cost'] ?? 0);
                $positionsPurchaseCost = (float) ($product['positions_purchase_cost'] ?? 0);
                $servicesCost = (float) ($product['services_cost'] ?? 0);
                $servicesPurchaseCost = (float) ($product['services_purchase_cost'] ?? 0);
                $productTotalCost = (float) ($product['total_cost'] ?? ($positionsCost + $servicesCost));
                $productPurchaseCost = (float) ($product['calculated_purchase_cost'] ?? ($positionsPurchaseCost + $servicesPurchaseCost));
                $productsCostSum += $positionsCost;
                $productsPurchaseCostSum += $positionsPurchaseCost;
                $servicesCostSum += $servicesCost;
                $servicesPurchaseCostSum += $servicesPurchaseCost;

                $typeName = trim((string) ($product['productTypeName'] ?? ''));
                if ($typeName !== '') {
                    if (! isset($productTypeStats[$typeName])) {
                        $productTypeStats[$typeName] = ['count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0];
                    }
                    $productTypeStats[$typeName]['count'] += 1;
                    $productTypeStats[$typeName]['sum'] += $productTotalCost;
                    $productTypeStats[$typeName]['purchase_sum'] += $productPurchaseCost;
                    $productTypeStats[$typeName]['profit_sum'] += $productTotalCost - $productPurchaseCost;
                }

                $materialName = trim((string) ($product['material'] ?? ''));
                if ($materialName !== '') {
                    if (! isset($materialStats[$materialName])) {
                        $materialStats[$materialName] = ['count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0];
                    }
                    $materialStats[$materialName]['count'] += 1;
                    $materialStats[$materialName]['sum'] += $positionsCost;
                    $materialStats[$materialName]['purchase_sum'] += $positionsPurchaseCost;
                    $materialStats[$materialName]['profit_sum'] += $positionsCost - $positionsPurchaseCost;
                }

                $serviceRows = $product['service_rows'] ?? [];
                if (! is_array($serviceRows)) {
                    $serviceRows = [];
                }

                foreach ($serviceRows as $serviceRow) {
                    if (! is_array($serviceRow)) {
                        continue;
                    }
                    $serviceName = trim((string) ($serviceRow['name'] ?? ''));
                    $serviceCost = (float) ($serviceRow['cost'] ?? 0);
                    $servicePurchaseCost = (float) ($serviceRow['purchase_cost'] ?? 0);
                    if ($serviceName === '' || $serviceCost <= 0) {
                        continue;
                    }
                    if (! isset($serviceStats[$serviceName])) {
                        $serviceStats[$serviceName] = ['count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0];
                    }
                    $serviceStats[$serviceName]['count'] += 1;
                    $serviceStats[$serviceName]['sum'] += $serviceCost;
                    $serviceStats[$serviceName]['purchase_sum'] += $servicePurchaseCost;
                    $serviceStats[$serviceName]['profit_sum'] += $serviceCost - $servicePurchaseCost;
                }
            }

            $orderPurchaseCost = $summaryPurchaseCost ?? ($productsPurchaseCostSum + $servicesPurchaseCostSum);
            $grossProfit = $orderTotal - $orderPurchaseCost;
            $marginPercent = $orderTotal > 0 ? ($grossProfit / $orderTotal) * 100 : 0.0;

            $rows[] = [
                'proposal_id' => (int) $proposal->id,
                'proposal_public_id' => (string) $proposal->public_id,
                'proposal_number' => (string) $proposal->proposal_number,
                'working_date' => $workingDateKyiv,
                'working_date_key' => $workingDateKyiv ? $workingDateKyiv->format('Y-m-d') : null,
                'user_name' => trim((string) ($proposal->user?->name ?? '—')),
                'client_id' => $resolvedClientId,
                'client_name' => $resolvedClientName,
                'total_cost' => $orderTotal,
                'purchase_cost' => $orderPurchaseCost,
                'gross_profit' => $grossProfit,
                'margin_percent' => $marginPercent,
                'total_cost_before_minimum' => $orderTotalBeforeMinimum,
                'corrections_count' => $correctionsCount,
                'minimum_applied' => $minimumOrderApplied || $minimumProductsApplied,
                'has_warnings' => $hasWarnings,
                'products_cost_sum' => $productsCostSum,
                'products_purchase_cost_sum' => $productsPurchaseCostSum,
                'services_cost_sum' => $servicesCostSum,
                'services_purchase_cost_sum' => $servicesPurchaseCostSum,
                'product_type_stats' => $productTypeStats,
                'material_stats' => $materialStats,
                'service_stats' => $serviceStats,
            ];
        }

        $proposalCount = count($rows);
        $totalRevenue = array_sum(array_map(static fn ($row) => (float) $row['total_cost'], $rows));
        $totalPurchaseCost = array_sum(array_map(static fn ($row) => (float) $row['purchase_cost'], $rows));
        $totalGrossProfit = array_sum(array_map(static fn ($row) => (float) $row['gross_profit'], $rows));
        $averageCheck = $proposalCount > 0 ? $totalRevenue / $proposalCount : 0.0;
        $medianCheck = $this->calculateMedian(array_map(static fn ($row) => (float) $row['total_cost'], $rows));
        $averageProfit = $proposalCount > 0 ? $totalGrossProfit / $proposalCount : 0.0;
        $marginPercent = $totalRevenue > 0 ? ($totalGrossProfit / $totalRevenue) * 100 : 0.0;

        $uniqueClients = [];
        foreach ($rows as $row) {
            if ($row['client_id']) {
                $uniqueClients['id:'.$row['client_id']] = true;
            } elseif (trim((string) $row['client_name']) !== '') {
                $uniqueClients['name:'.mb_strtolower(trim((string) $row['client_name']), 'UTF-8')] = true;
            }
        }

        $totalCorrections = array_sum(array_map(static fn ($row) => (int) $row['corrections_count'], $rows));
        $withCorrections = count(array_filter($rows, static fn ($row) => (int) $row['corrections_count'] > 0));
        $withMinimum = count(array_filter($rows, static fn ($row) => (bool) $row['minimum_applied']));
        $withWarnings = count(array_filter($rows, static fn ($row) => (bool) $row['has_warnings']));
        $lossCount = count(array_filter($rows, static fn ($row) => (float) $row['gross_profit'] < 0));
        $breakEvenCount = count(array_filter($rows, static fn ($row) => abs((float) $row['gross_profit']) < 0.000001));

        $dailyMap = [];
        $managerMap = [];
        $clientMap = [];
        $productTypeMap = [];
        $materialMap = [];
        $serviceMap = [];

        foreach ($rows as $row) {
            $dateKey = $row['working_date_key'];
            if ($dateKey) {
                if (! isset($dailyMap[$dateKey])) {
                    $dailyMap[$dateKey] = [
                        'count' => 0,
                        'sum' => 0.0,
                        'purchase_sum' => 0.0,
                        'profit_sum' => 0.0,
                        'corrections' => 0,
                    ];
                }
                $dailyMap[$dateKey]['count'] += 1;
                $dailyMap[$dateKey]['sum'] += (float) $row['total_cost'];
                $dailyMap[$dateKey]['purchase_sum'] += (float) $row['purchase_cost'];
                $dailyMap[$dateKey]['profit_sum'] += (float) $row['gross_profit'];
                $dailyMap[$dateKey]['corrections'] += (int) $row['corrections_count'];
            }

            $managerKey = $row['user_name'] !== '' ? $row['user_name'] : '—';
            if (! isset($managerMap[$managerKey])) {
                $managerMap[$managerKey] = ['name' => $managerKey, 'count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0, 'corrections' => 0];
            }
            $managerMap[$managerKey]['count'] += 1;
            $managerMap[$managerKey]['sum'] += (float) $row['total_cost'];
            $managerMap[$managerKey]['purchase_sum'] += (float) $row['purchase_cost'];
            $managerMap[$managerKey]['profit_sum'] += (float) $row['gross_profit'];
            $managerMap[$managerKey]['corrections'] += (int) $row['corrections_count'];

            $clientKey = $row['client_id']
                ? 'id:'.$row['client_id']
                : 'name:'.mb_strtolower(trim((string) $row['client_name']), 'UTF-8');
            $clientName = trim((string) $row['client_name']) !== '' ? (string) $row['client_name'] : '—';
            if (! isset($clientMap[$clientKey])) {
                $clientMap[$clientKey] = ['name' => $clientName, 'count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0, 'corrections' => 0, 'warnings' => 0];
            }
            $clientMap[$clientKey]['count'] += 1;
            $clientMap[$clientKey]['sum'] += (float) $row['total_cost'];
            $clientMap[$clientKey]['purchase_sum'] += (float) $row['purchase_cost'];
            $clientMap[$clientKey]['profit_sum'] += (float) $row['gross_profit'];
            $clientMap[$clientKey]['corrections'] += (int) $row['corrections_count'];
            $clientMap[$clientKey]['warnings'] += $row['has_warnings'] ? 1 : 0;

            foreach ($row['product_type_stats'] as $name => $stat) {
                if (! isset($productTypeMap[$name])) {
                    $productTypeMap[$name] = ['name' => $name, 'count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0];
                }
                $productTypeMap[$name]['count'] += (int) ($stat['count'] ?? 0);
                $productTypeMap[$name]['sum'] += (float) ($stat['sum'] ?? 0);
                $productTypeMap[$name]['purchase_sum'] += (float) ($stat['purchase_sum'] ?? 0);
                $productTypeMap[$name]['profit_sum'] += (float) ($stat['profit_sum'] ?? 0);
            }

            foreach ($row['material_stats'] as $name => $stat) {
                if (! isset($materialMap[$name])) {
                    $materialMap[$name] = ['name' => $name, 'count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0];
                }
                $materialMap[$name]['count'] += (int) ($stat['count'] ?? 0);
                $materialMap[$name]['sum'] += (float) ($stat['sum'] ?? 0);
                $materialMap[$name]['purchase_sum'] += (float) ($stat['purchase_sum'] ?? 0);
                $materialMap[$name]['profit_sum'] += (float) ($stat['profit_sum'] ?? 0);
            }

            foreach ($row['service_stats'] as $name => $stat) {
                if (! isset($serviceMap[$name])) {
                    $serviceMap[$name] = ['name' => $name, 'count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0];
                }
                $serviceMap[$name]['count'] += (int) ($stat['count'] ?? 0);
                $serviceMap[$name]['sum'] += (float) ($stat['sum'] ?? 0);
                $serviceMap[$name]['purchase_sum'] += (float) ($stat['purchase_sum'] ?? 0);
                $serviceMap[$name]['profit_sum'] += (float) ($stat['profit_sum'] ?? 0);
            }
        }

        $labels = [];
        $ordersSeries = [];
        $revenueSeries = [];
        $purchaseSeries = [];
        $profitSeries = [];
        $marginSeries = [];
        $avgSeries = [];
        $correctionsSeries = [];

        if ($proposalCount > 0) {
            if ($from && $to) {
                $periodRange = CarbonPeriod::create($from->copy()->startOfDay(), '1 day', $to->copy()->startOfDay());
                foreach ($periodRange as $day) {
                    $key = $day->format('Y-m-d');
                    $dayData = $dailyMap[$key] ?? ['count' => 0, 'sum' => 0.0, 'purchase_sum' => 0.0, 'profit_sum' => 0.0, 'corrections' => 0];
                    $labels[] = $day->format('d.m');
                    $ordersSeries[] = (int) ($dayData['count'] ?? 0);
                    $revenueSeries[] = round((float) ($dayData['sum'] ?? 0), 2);
                    $purchaseSeries[] = round((float) ($dayData['purchase_sum'] ?? 0), 2);
                    $profitSeries[] = round((float) ($dayData['profit_sum'] ?? 0), 2);
                    $marginSeries[] = (float) ($dayData['sum'] ?? 0) > 0 ? round((((float) ($dayData['profit_sum'] ?? 0)) / ((float) ($dayData['sum'] ?? 0))) * 100, 2) : 0;
                    $avgSeries[] = (int) ($dayData['count'] ?? 0) > 0 ? round(((float) ($dayData['sum'] ?? 0)) / ((int) ($dayData['count'] ?? 0)), 2) : 0;
                    $correctionsSeries[] = (int) ($dayData['corrections'] ?? 0);
                }
            } else {
                ksort($dailyMap);
                foreach ($dailyMap as $key => $dayData) {
                    $day = Carbon::createFromFormat('Y-m-d', $key, $timezone);
                    $labels[] = $day->format('d.m');
                    $ordersSeries[] = (int) ($dayData['count'] ?? 0);
                    $revenueSeries[] = round((float) ($dayData['sum'] ?? 0), 2);
                    $purchaseSeries[] = round((float) ($dayData['purchase_sum'] ?? 0), 2);
                    $profitSeries[] = round((float) ($dayData['profit_sum'] ?? 0), 2);
                    $marginSeries[] = (float) ($dayData['sum'] ?? 0) > 0 ? round((((float) ($dayData['profit_sum'] ?? 0)) / ((float) ($dayData['sum'] ?? 0))) * 100, 2) : 0;
                    $avgSeries[] = (int) ($dayData['count'] ?? 0) > 0 ? round(((float) ($dayData['sum'] ?? 0)) / ((int) ($dayData['count'] ?? 0)), 2) : 0;
                    $correctionsSeries[] = (int) ($dayData['corrections'] ?? 0);
                }
            }
        }

        $productsRevenue = array_sum(array_map(static fn ($row) => (float) $row['products_cost_sum'], $rows));
        $productsPurchase = array_sum(array_map(static fn ($row) => (float) $row['products_purchase_cost_sum'], $rows));
        $servicesRevenue = array_sum(array_map(static fn ($row) => (float) $row['services_cost_sum'], $rows));
        $servicesPurchase = array_sum(array_map(static fn ($row) => (float) $row['services_purchase_cost_sum'], $rows));

        $topClients = collect(array_values($clientMap))
            ->map(function ($item) {
                $sum = (float) ($item['sum'] ?? 0);
                $purchase = (float) ($item['purchase_sum'] ?? 0);
                $item['margin_percent'] = $sum > 0 ? round((((float) ($item['profit_sum'] ?? 0)) / $sum) * 100, 2) : 0;
                $item['avg_profit'] = (int) ($item['count'] ?? 0) > 0 ? round(((float) ($item['profit_sum'] ?? 0)) / ((int) $item['count']), 2) : 0;
                $item['purchase_sum'] = $purchase;

                return $item;
            })
            ->sortByDesc('profit_sum')
            ->take(10)
            ->values();
        $topManagers = collect(array_values($managerMap))
            ->map(function ($item) {
                $sum = (float) ($item['sum'] ?? 0);
                $item['margin_percent'] = $sum > 0 ? round((((float) ($item['profit_sum'] ?? 0)) / $sum) * 100, 2) : 0;

                return $item;
            })
            ->sortByDesc('profit_sum')
            ->take(10)
            ->values();
        $topProductTypes = collect(array_values($productTypeMap))
            ->map(function ($item) {
                $sum = (float) ($item['sum'] ?? 0);
                $item['margin_percent'] = $sum > 0 ? round((((float) ($item['profit_sum'] ?? 0)) / $sum) * 100, 2) : 0;

                return $item;
            })
            ->sortByDesc('profit_sum')
            ->take(10)
            ->values();
        $topMaterials = collect(array_values($materialMap))
            ->map(function ($item) {
                $sum = (float) ($item['sum'] ?? 0);
                $item['margin_percent'] = $sum > 0 ? round((((float) ($item['profit_sum'] ?? 0)) / $sum) * 100, 2) : 0;

                return $item;
            })
            ->sortByDesc('profit_sum')
            ->take(10)
            ->values();
        $topServices = collect(array_values($serviceMap))
            ->map(function ($item) {
                $count = (int) ($item['count'] ?? 0);
                $sum = (float) ($item['sum'] ?? 0);
                $item['avg'] = $count > 0 ? round($sum / $count, 2) : 0;
                $item['margin_percent'] = $sum > 0 ? round((((float) ($item['profit_sum'] ?? 0)) / $sum) * 100, 2) : 0;

                return $item;
            })
            ->sortByDesc('profit_sum')
            ->take(10)
            ->values();

        $topProfitableProposals = collect($rows)
            ->sortByDesc('gross_profit')
            ->take(10)
            ->map(function ($row) {
                return [
                    'proposal_id' => (int) $row['proposal_id'],
                    'proposal_public_id' => (string) $row['proposal_public_id'],
                    'proposal_number' => (string) $row['proposal_number'],
                    'client_name' => (string) ($row['client_name'] ?: '—'),
                    'total_cost' => (float) $row['total_cost'],
                    'purchase_cost' => (float) $row['purchase_cost'],
                    'gross_profit' => (float) $row['gross_profit'],
                ];
            })
            ->values();

        $topLossProposals = collect($rows)
            ->filter(static fn ($row) => (float) $row['gross_profit'] < 0)
            ->sortBy('gross_profit')
            ->take(10)
            ->map(function ($row) {
                return [
                    'proposal_id' => (int) $row['proposal_id'],
                    'proposal_public_id' => (string) $row['proposal_public_id'],
                    'proposal_number' => (string) $row['proposal_number'],
                    'client_name' => (string) ($row['client_name'] ?: '—'),
                    'total_cost' => (float) $row['total_cost'],
                    'purchase_cost' => (float) $row['purchase_cost'],
                    'gross_profit' => (float) $row['gross_profit'],
                ];
            })
            ->values();

        return view('dashboard', [
            'activeTab' => $activeTab,
            'filters' => [
                'period' => $period,
                'from' => $from ? $from->format('Y-m-d') : '',
                'to' => $to ? $to->format('Y-m-d') : '',
                'client_id' => $selectedClientIds,
            ],
            'periodError' => $periodError,
            'clients' => $clients,
            'kpi' => [
                'proposal_count' => $proposalCount,
                'total_revenue' => round($totalRevenue, 2),
                'total_purchase_cost' => round($totalPurchaseCost, 2),
                'gross_profit' => round($totalGrossProfit, 2),
                'margin_percent' => round($marginPercent, 2),
                'average_check' => round($averageCheck, 2),
                'median_check' => round($medianCheck, 2),
                'average_profit' => round($averageProfit, 2),
                'unique_clients' => count($uniqueClients),
                'with_corrections' => $withCorrections,
                'with_corrections_share' => $proposalCount > 0 ? round(($withCorrections / $proposalCount) * 100, 2) : 0,
                'total_corrections' => $totalCorrections,
                'with_minimum' => $withMinimum,
                'with_warnings' => $withWarnings,
                'with_warnings_share' => $proposalCount > 0 ? round(($withWarnings / $proposalCount) * 100, 2) : 0,
                'loss_count' => $lossCount,
                'break_even_count' => $breakEvenCount,
                'products_revenue' => round($productsRevenue, 2),
                'products_purchase' => round($productsPurchase, 2),
                'products_profit' => round($productsRevenue - $productsPurchase, 2),
                'services_revenue' => round($servicesRevenue, 2),
                'services_purchase' => round($servicesPurchase, 2),
                'services_profit' => round($servicesRevenue - $servicesPurchase, 2),
            ],
            'series' => [
                'labels' => $labels,
                'orders' => $ordersSeries,
                'revenue' => $revenueSeries,
                'purchase' => $purchaseSeries,
                'profit' => $profitSeries,
                'margin' => $marginSeries,
                'avg' => $avgSeries,
                'corrections' => $correctionsSeries,
            ],
            'topClients' => $topClients,
            'topManagers' => $topManagers,
            'topProductTypes' => $topProductTypes,
            'topMaterials' => $topMaterials,
            'topServices' => $topServices,
            'topProfitableProposals' => $topProfitableProposals,
            'topLossProposals' => $topLossProposals,
            'dashboardPermissions' => [
                'show_kpi' => $permissions->can($user, 'analytics_show_kpi'),
                'show_charts' => $permissions->can($user, 'analytics_show_charts'),
                'show_tables' => $permissions->can($user, 'analytics_show_tables'),
                'show_finance' => $permissions->can($user, 'analytics_finance_access'),
                'show_proposals_tab' => $canViewProposalsAnalytics,
                'show_orders_tab' => $canViewOrdersAnalytics,
                'can_open_proposal' => $permissions->can($user, 'orders_proposals'),
            ],
        ]);
    }

    private function ordersAnalytics(Request $request, PermissionService $permissions)
    {
        $user = $request->user();
        $timezone = 'Europe/Kiev';
        $now = now($timezone);
        $period = (string) $request->query('period', 'ytd');
        if (! in_array($period, ['all', 'ytd', 'qtd', 'last_90_days', 'last_180_days', 'mtd', 'wtd', 'custom'], true)) {
            $period = 'ytd';
        }

        $from = null;
        $to = null;
        $periodError = null;

        if ($period !== 'all') {
            if ($period === 'ytd') {
                $from = $now->copy()->startOfYear()->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'qtd') {
                $from = $now->copy()->startOfQuarter()->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'last_90_days') {
                $from = $now->copy()->subDays(89)->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'last_180_days') {
                $from = $now->copy()->subDays(179)->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'wtd') {
                $from = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
                $to = $now->copy()->endOfDay();
            } elseif ($period === 'custom') {
                $fromInput = trim((string) $request->query('from', ''));
                $toInput = trim((string) $request->query('to', ''));

                if ($fromInput !== '' && $toInput !== '') {
                    try {
                        $from = Carbon::createFromFormat('Y-m-d', $fromInput, $timezone)->startOfDay();
                        $to = Carbon::createFromFormat('Y-m-d', $toInput, $timezone)->endOfDay();
                    } catch (\Throwable) {
                        $periodError = 'Некоректно вказано період. Вкажіть дати у форматі РРРР-ММ-ДД.';
                    }
                } else {
                    $periodError = 'Для кастомного періоду потрібно вказати обидві дати: "Від" і "До".';
                }

                if ($from && $to && $from->gt($to)) {
                    $periodError = 'Дата "Від" не може бути пізніше дати "До".';
                }

                if ($periodError) {
                    $period = 'ytd';
                    $from = $now->copy()->startOfYear()->startOfDay();
                    $to = $now->copy()->endOfDay();
                    $periodError .= ' Кастомний період не застосовано. Показано дані з початку поточного року.';
                }
            } else {
                $from = $now->copy()->startOfMonth()->startOfDay();
                $to = $now->copy()->endOfDay();
            }
        }

        $selectedClientIds = collect((array) $request->query('client_id', []))
            ->filter(static fn ($value) => is_numeric($value))
            ->map(static fn ($value) => (int) $value)
            ->unique()
            ->values()
            ->all();

        $ownOrdersOnly = $permissions->orderScope($user) === 'own';
        $visibleOrderClientIds = Order::query()
            ->when($ownOrdersOnly, fn ($query) => $query->where('created_by', $user?->id))
            ->whereNotNull('client_id')
            ->distinct()
            ->pluck('client_id');

        $clients = Client::query()
            ->whereIn('id', $visibleOrderClientIds)
            ->orderBy('name')
            ->get(['id', 'public_id', 'name']);

        $paymentTotals = DB::table('client_payments')
            ->selectRaw('order_id, SUM(amount_uah) as total')
            ->whereNotNull('order_id')
            ->groupBy('order_id');

        $ordersQuery = Order::query()
            ->leftJoinSub($paymentTotals, 'dashboard_order_payment_totals', function ($join): void {
                $join->on('dashboard_order_payment_totals.order_id', '=', 'orders.id');
            })
            ->select('orders.*')
            ->addSelect(DB::raw('COALESCE(dashboard_order_payment_totals.total, 0) as linked_payments_total'))
            ->with(['client:id,public_id,name', 'createdBy:id,name']);

        if ($ownOrdersOnly) {
            $ordersQuery->where('orders.created_by', $user?->id);
        }

        if ($from && $to) {
            $ordersQuery->whereBetween('orders.updated_at', [$from->copy()->utc(), $to->copy()->utc()]);
        }
        if ($selectedClientIds !== []) {
            $ordersQuery->whereIn('orders.client_id', $selectedClientIds);
        }

        $orders = $ordersQuery->latest('orders.updated_at')->get();
        $statusDefinitions = [
            'unpaid' => ['label' => 'Не сплачено', 'className' => 'border-red-300 bg-rose-100 text-red-800'],
            'partial' => ['label' => 'Частково сплачено', 'className' => 'border-orange-500 bg-yellow-100 text-orange-800'],
            'paid' => ['label' => 'Сплачено', 'className' => 'border-green-300 bg-green-100 text-green-800'],
            'overpaid' => ['label' => 'Є переплата', 'className' => 'border-blue-400 bg-teal-100 text-blue-800'],
        ];
        $statusStats = collect($statusDefinitions)->map(fn (array $definition, string $key): array => [
            'key' => $key,
            ...$definition,
            'count' => 0,
            'total_cost' => 0.0,
            'payments_total' => 0.0,
            'amount_due' => 0.0,
        ])->all();

        $orderStatusStats = collect(Order::STATUSES)->map(fn (string $label, string $key): array => [
            'key' => $key,
            'label' => $label,
            'className' => Order::statusStyle($key),
            'count' => 0,
            'total_cost' => 0.0,
            'payments_total' => 0.0,
            'amount_due' => 0.0,
        ])->all();

        $analyticsOrders = $orders->map(function (Order $order) use (&$statusStats, &$orderStatusStats): array {
            $totalCost = (float) $order->total_cost;
            $paymentsTotal = (float) $order->linked_payments_total;
            $amountDue = $totalCost - $paymentsTotal;

            $status = match (true) {
                $paymentsTotal <= 0 => 'unpaid',
                $paymentsTotal < $totalCost => 'partial',
                abs($paymentsTotal - $totalCost) < 0.005 => 'paid',
                default => 'overpaid',
            };

            $orderStatus = array_key_exists((string) $order->status, Order::STATUSES)
                ? (string) $order->status
                : Order::STATUS_NEW;

            if ($orderStatus !== Order::STATUS_CANCELLED) {
                $statusStats[$status]['count']++;
                $statusStats[$status]['total_cost'] += $totalCost;
                $statusStats[$status]['payments_total'] += $paymentsTotal;
                $statusStats[$status]['amount_due'] += $amountDue;
            }

            $isMergedSourceOrder = $orderStatus === Order::STATUS_CANCELLED
                && is_array($order->items)
                && $order->items === []
                && abs($totalCost) < 0.005
                && abs($paymentsTotal) < 0.005
                && abs($amountDue) < 0.005;

            if (! $isMergedSourceOrder) {
                $orderStatusStats[$orderStatus]['count']++;
                $orderStatusStats[$orderStatus]['total_cost'] += $totalCost;
                $orderStatusStats[$orderStatus]['payments_total'] += $paymentsTotal;
                $orderStatusStats[$orderStatus]['amount_due'] += $amountDue;
            }

            return [
                'public_id' => $order->public_id,
                'number' => $order->order_number,
                'client_id' => $order->client_id,
                'client_public_id' => $order->client?->public_id,
                'client_key' => $order->client_id
                    ? 'id:'.$order->client_id
                    : 'name:'.mb_strtolower(trim((string) $order->customer_name), 'UTF-8'),
                'customer' => $order->client?->name ?: ($order->customer_name ?: '—'),
                'user' => $order->createdBy?->name ?? '—',
                'updated_at' => $order->updated_at,
                'total_cost' => $totalCost,
                'payments_total' => $paymentsTotal,
                'amount_due' => $amountDue,
                'status' => $status,
                'is_debtor' => in_array($status, ['unpaid', 'partial'], true) && $amountDue > 0,
                'status_label' => $statusStats[$status]['label'],
                'status_class' => $statusStats[$status]['className'],
                'order_status' => $orderStatus,
                'order_status_label' => $orderStatusStats[$orderStatus]['label'],
                'order_status_class' => $orderStatusStats[$orderStatus]['className'],
                'is_merged_source_order' => $isMergedSourceOrder,
            ];
        });

        $ordersForPeriodList = $analyticsOrders
            ->reject(static fn (array $order): bool => $order['order_status'] === Order::STATUS_CANCELLED)
            ->values();
        $ordersForPaymentStatusDetails = $ordersForPeriodList;
        $paymentStatusClients = [];
        if ($permissions->can($user, 'analytics_orders_show_kpi') && $permissions->can($user, 'analytics_orders_show_tables')) {
            $showPaymentClientFinance = $permissions->can($user, 'analytics_orders_finance_access');
            foreach (array_keys($statusDefinitions) as $paymentStatus) {
                $paymentStatusClients[$paymentStatus] = $ordersForPaymentStatusDetails
                    ->where('status', $paymentStatus)
                    ->groupBy('client_key')
                    ->map(function ($clientOrders) use ($showPaymentClientFinance): array {
                        $firstOrder = $clientOrders->first();
                        $row = [
                            'client_name' => $firstOrder['customer'],
                            'client_public_id' => $firstOrder['client_public_id'],
                            'orders_count' => $clientOrders->count(),
                        ];
                        if ($showPaymentClientFinance) {
                            $row['total_cost'] = round($clientOrders->sum('total_cost'), 2);
                        }

                        return $row;
                    })
                    ->sortByDesc($showPaymentClientFinance ? 'total_cost' : 'orders_count')
                    ->values();
            }
        }
        $ordersForStatusDetails = $analyticsOrders
            ->reject(static fn (array $order): bool => $order['is_merged_source_order'])
            ->values();

        $orderCount = $analyticsOrders->count();
        $totalCost = $analyticsOrders->sum('total_cost');
        $paymentsTotal = $analyticsOrders->sum('payments_total');
        $debtorClients = $ordersForPeriodList
            ->filter(static fn (array $order): bool => $order['is_debtor'])
            ->groupBy('client_key')
            ->map(function ($clientOrders): array {
                $firstOrder = $clientOrders->first();

                return [
                    'client_id' => $firstOrder['client_id'],
                    'client_public_id' => $firstOrder['client_public_id'],
                    'client_name' => $firstOrder['customer'],
                    'orders_count' => $clientOrders->count(),
                    'total_cost' => round($clientOrders->sum('total_cost'), 2),
                    'payments_total' => round($clientOrders->sum('payments_total'), 2),
                    'debt_total' => round($clientOrders->sum('amount_due'), 2),
                ];
            })
            ->sortByDesc('debt_total')
            ->values();

        $clientPaymentBalances = DB::table('client_payments')
            ->selectRaw('client_id')
            ->selectRaw("SUM(CASE WHEN payment_type = 'prepayment' THEN amount_uah ELSE 0 END) - SUM(CASE WHEN is_from_overpayment = 1 THEN amount_uah ELSE 0 END) as balance")
            ->groupBy('client_id');
        $investorClients = Client::query()
            ->joinSub($clientPaymentBalances, 'dashboard_client_payment_balances', function ($join): void {
                $join->on('dashboard_client_payment_balances.client_id', '=', 'clients.id');
            })
            ->when($selectedClientIds !== [], fn ($query) => $query->whereIn('clients.id', $selectedClientIds))
            ->whereIn('clients.id', $visibleOrderClientIds)
            ->whereRaw('dashboard_client_payment_balances.balance > 0')
            ->orderByDesc('dashboard_client_payment_balances.balance')
            ->get([
                'clients.id',
                'clients.public_id',
                'clients.name',
                DB::raw('dashboard_client_payment_balances.balance as overpayment_total'),
            ])
            ->map(fn (Client $client): array => [
                'client_id' => $client->id,
                'client_public_id' => $client->public_id,
                'client_name' => $client->name,
                'overpayment_total' => round((float) $client->overpayment_total, 2),
            ])
            ->values();
        $debtorTotal = $debtorClients->sum('debt_total');
        $investorTotal = $investorClients->sum('overpayment_total');

        return view('dashboard-orders', [
            'activeTab' => 'orders',
            'filters' => [
                'period' => $period,
                'from' => $from?->format('Y-m-d') ?? '',
                'to' => $to?->format('Y-m-d') ?? '',
                'client_id' => $selectedClientIds,
            ],
            'periodError' => $periodError,
            'clients' => $clients,
            'kpi' => [
                'order_count' => $orderCount,
                'total_cost' => round($totalCost, 2),
                'payments_total' => round($paymentsTotal, 2),
                'amount_due' => round($totalCost - $paymentsTotal, 2),
                'average_check' => $orderCount > 0 ? round($totalCost / $orderCount, 2) : 0,
                'unique_clients' => $analyticsOrders
                    ->pluck('client_key')
                    ->filter(fn (string $key): bool => $key !== 'name:')
                    ->unique()
                    ->count(),
                'debtor_clients' => $debtorClients->count(),
                'debt_total' => round($debtorTotal, 2),
                'investor_clients' => $investorClients->count(),
                'investor_total' => round($investorTotal, 2),
            ],
            'statusStats' => array_values($statusStats),
            'orderStatusStats' => array_values(array_filter(
                $orderStatusStats,
                static fn (array $status): bool => $status['count'] > 0,
            )),
            'debtorClients' => $debtorClients,
            'investorClients' => $investorClients,
            'analyticsOrders' => $ordersForPeriodList->take(100)->values(),
            'paymentStatusAnalyticsOrders' => $ordersForPaymentStatusDetails,
            'paymentStatusClients' => $paymentStatusClients,
            'orderStatusAnalyticsOrders' => $ordersForStatusDetails,
            'dashboardPermissions' => [
                'show_kpi' => $permissions->can($user, 'analytics_orders_show_kpi'),
                'show_charts' => $permissions->can($user, 'analytics_orders_show_charts'),
                'show_tables' => $permissions->can($user, 'analytics_orders_show_tables'),
                'show_finance' => $permissions->can($user, 'analytics_orders_finance_access'),
                'show_proposals_tab' => $permissions->canViewProposalAnalytics($user),
                'show_orders_tab' => $permissions->canViewOrderAnalytics($user),
                'can_open_order' => $permissions->can($user, 'orders'),
                'can_open_client' => $permissions->can($user, 'orders_clients_manage'),
            ],
        ]);
    }

    private function calculateMedian(array $values): float
    {
        $values = array_values(array_filter($values, static fn ($v) => is_numeric($v)));
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        sort($values, SORT_NUMERIC);
        $middle = (int) floor($count / 2);

        if ($count % 2 === 0) {
            return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
        }

        return (float) $values[$middle];
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (float) $value > 0;
        }

        if (is_string($value)) {
            $normalized = mb_strtolower(trim($value), 'UTF-8');

            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
