<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Job;
use App\Models\Shop;
use App\Models\Shipment;
use App\Models\FulfillmentService;
use App\Models\PartnerProfile;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\AdminActivityLog;
use App\Models\BillingCharge;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use App\Models\PrintArea;
use App\Models\ProductVariant;
use App\Models\CustomProduct;
use App\Models\Artwork;
use App\Services\BillingService;
use App\Services\ShopifyService;
use App\Services\SquareWalletService;
use Square\Exceptions\SquareException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CrmController extends Controller
{
    /**
     * Get config from app config
     */
    private function getConfig()
    {
        return config('crm');
    }

    /**
     * Get navigation menu
     */
    private function getNavigation()
    {
        $config = $this->getConfig();
        return $config['navigation'] ?? [];
    }

    /**
     * Get app branding
     */
    private function getBranding()
    {
        $config = $this->getConfig();
        return $config['branding'] ?? [];
    }

    /**
     * Get theme colors
     */
    private function getTheme()
    {
        $config = $this->getConfig();
        return $config['theme'] ?? [];
    }

    /**
     * Get features config
     */
    private function getFeatures()
    {
        $config = $this->getConfig();
        return $config['features'] ?? [];
    }

    /**
     * Get status configurations
     */
    private function getStatuses()
    {
        $config = $this->getConfig();
        return $config['statuses'] ?? [];
    }

    /**
     * Prepare data for views
     */
    public function prepareViewData(): array
    {
        $route = request()->route();
        $routeName = $route ? $route->getName() : null;
        $routeParams = $route ? $route->parameters() : [];
        $headerNotificationsPayload = $this->buildHeaderNotifications();

        return [
            'config' => $this->getConfig(),
            'branding' => $this->getBranding(),
            'theme' => $this->getTheme(),
            'features' => $this->getFeatures(),
            'navigation' => $this->getNavigation(),
            'statuses' => $this->getStatuses(),
            'breadcrumbs' => $this->buildBreadcrumbs($routeName, $routeParams),
            'headerNotifications' => $headerNotificationsPayload['notifications'],
            'headerNotificationCount' => $headerNotificationsPayload['unread_count'],
        ];
    }
    /**
     * POST /api/v1/shipments
     * Create a new shipment and send fulfillment request to Shopify
     */
    private function getStoreStatusOptions(): array
    {
        return ['active', 'suspended', 'uninstalled'];
    }

    /**
     * Product status options for CRM filters/forms.
     */
    private function getProductStatusOptions(): array
    {
        return ['active', 'draft', 'archived', 'inactive'];
    }
    /**
     * GET /crm/dashboard
     * Display the CRM dashboard
     */
    private function buildBreadcrumbs(?string $routeName, array $routeParams = []): array
    {
        $dashboardCrumb = ['label' => 'Dashboard', 'url' => route('crm.dashboard')];

        switch ($routeName) {
            case 'crm.dashboard':
                return [['label' => 'Dashboard', 'url' => null]];

            case 'crm.orders':
                return [$dashboardCrumb, ['label' => 'Orders / Jobs', 'url' => null]];

            case 'crm.transactions':
                return [$dashboardCrumb, ['label' => 'Transactions', 'url' => null]];

            case 'crm.job-detail':
                return [
                    $dashboardCrumb,
                    ['label' => 'Orders / Jobs', 'url' => route('crm.orders')],
                    ['label' => 'Job #' . ($routeParams['jobId'] ?? ''), 'url' => null],
                ];

            case 'crm.order-detail':
                return [
                    $dashboardCrumb,
                    ['label' => 'Orders / Jobs', 'url' => route('crm.orders')],
                    ['label' => 'Order #' . ($routeParams['orderId'] ?? ''), 'url' => null],
                ];

            case 'crm.shipping':
                return [$dashboardCrumb, ['label' => 'Shipping', 'url' => null]];

            case 'crm.shipping-detail':
                return [
                    $dashboardCrumb,
                    ['label' => 'Shipping', 'url' => route('crm.shipping')],
                    ['label' => 'Shipment #' . ($routeParams['shipmentId'] ?? ''), 'url' => null],
                ];

            case 'crm.stores':
                return [$dashboardCrumb, ['label' => 'Stores', 'url' => null]];

            case 'crm.store-detail':
                return [
                    $dashboardCrumb,
                    ['label' => 'Stores', 'url' => route('crm.stores')],
                    ['label' => 'Store #' . ($routeParams['storeId'] ?? ''), 'url' => null],
                ];

            case 'crm.print-areas.index':
                return [
                    $dashboardCrumb,
                    ['label' => 'Print Areas', 'url' => null],
                ];

            case 'crm.print-areas.create':
                return [
                    $dashboardCrumb,
                    ['label' => 'Print Areas', 'url' => route('crm.print-areas.index')],
                    ['label' => 'Add Print Area', 'url' => null],
                ];

            case 'crm.print-areas.edit':
                return [
                    $dashboardCrumb,
                    ['label' => 'Print Areas', 'url' => route('crm.print-areas.index')],
                    ['label' => 'Edit Print Area', 'url' => null],
                ];

            case 'crm.print-areas.designer':
                return [
                    $dashboardCrumb,
                    ['label' => 'Print Areas', 'url' => route('crm.print-areas.index')],
                    ['label' => 'Preview on Products', 'url' => null],
                ];

            case 'crm.print-areas.show':
                return [
                    $dashboardCrumb,
                    ['label' => 'Print Areas', 'url' => route('crm.print-areas.index')],
                    ['label' => 'Print Area #' . ($routeParams['id'] ?? ''), 'url' => null],
                ];
            case 'crm.products':
                return [$dashboardCrumb, ['label' => 'Products', 'url' => null]];
            case 'crm.product-categories.index':
                return [$dashboardCrumb, ['label' => 'Product Categories', 'url' => null]];
            case 'crm.products.create':
                return [
                    $dashboardCrumb,
                    ['label' => 'Products', 'url' => route('crm.products')],
                    ['label' => 'Add Product', 'url' => null],
                ];
            case 'crm.products.edit':
                return [
                    $dashboardCrumb,
                    ['label' => 'Products', 'url' => route('crm.products')],
                    ['label' => 'Edit Product', 'url' => null],
                ];
            case 'crm.products.view':
                return [
                    $dashboardCrumb,
                    ['label' => 'Products', 'url' => route('crm.products')],
                    ['label' => 'Product Details', 'url' => null],
                ];

            case 'crm.reports':
                return [$dashboardCrumb, ['label' => 'Reports', 'url' => null]];

            case 'crm.settings':
                return [$dashboardCrumb, ['label' => 'Settings', 'url' => null]];

            case 'crm.notifications':
                return [$dashboardCrumb, ['label' => 'Notifications', 'url' => null]];
            case 'crm.users':
                return [$dashboardCrumb, ['label' => 'Users', 'url' => null]];

            default:
                return [['label' => 'Dashboard', 'url' => null]];
        }
    }
    /**
     * Handle Shopify OAuth callback and exchange code for access token
     */
    private function resolveApiUser()
    {
        return auth()->user() ?? auth('sanctum')->user();
    }
    /**
     * POST /api/v1/orders/{order_id}/items
     * Create order items for a specific order
     */
    private function resolveNotificationIcon(string $type, string $status = ''): string
    {
        if ($type === 'shipment') {
            return 'S';
        }

        if ($type === 'job') {
            return 'J';
        }

        if (in_array($status, ['failed', 'exception', 'cancelled'], true)) {
            return 'E';
        }

        return 'O';
    }
    /**
     * POST /api/v1/orders
     * Create or update an order record based on Shopify webhook data
     */
    private function buildNotificationPool(int $limit = 60): \Illuminate\Support\Collection
    {
        $limit = max(1, min($limit, 300));
        $cacheKey = 'crm.notification_pool.' . $limit;

        return Cache::remember($cacheKey, now()->addSeconds(30), function () use ($limit) {
            $orderNotifications = Order::with('shop')
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get()
                ->map(function ($order) {
                    $title = 'Order #' . ($order->order_number ?: $order->id);
                    $shopDomain = $order->shop->shop_domain ?? 'Unknown store';
                    $status = strtolower((string) $order->fulfillment_status);
                    return [
                        'id' => 'order_' . $order->id,
                        'entity_type' => 'order',
                        'entity_id' => (int) $order->id,
                        'avatar' => $this->resolveNotificationIcon('order', $status),
                        'title' => $title,
                        'message' => 'Order update from ' . $shopDomain,
                        'status' => $status !== '' ? $status : 'pending',
                        'text_html' => '<strong>' . e($title) . '</strong> - ' . e('Order update from ' . $shopDomain),
                        'url' => route('crm.order-detail', $order->id),
                        'created_at' => $order->created_at,
                    ];
                });

            $jobNotifications = Job::with('shop')
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get()
                ->map(function ($job) {
                    $status = strtoupper(str_replace('_', ' ', (string) $job->status));
                    return [
                        'id' => 'job_' . $job->id,
                        'entity_type' => 'job',
                        'entity_id' => (int) $job->id,
                        'avatar' => $this->resolveNotificationIcon('job', (string) $job->status),
                        'title' => 'Job #' . (string) $job->id,
                        'message' => $status,
                        'status' => strtolower((string) $job->status),
                        'text_html' => '<strong>Job #' . e((string) $job->id) . '</strong> - ' . e($status),
                        'url' => route('crm.job-detail', $job->id),
                        'created_at' => $job->created_at,
                    ];
                });

            $shipmentNotifications = Shipment::with('shop')
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get()
                ->map(function ($shipment) {
                    $shipmentId = $shipment->shipment_id ?: $shipment->id;
                    $shopDomain = $shipment->shop->shop_domain ?? 'Unknown store';
                    $status = strtolower((string) $shipment->status);
                    return [
                        'id' => 'shipment_' . $shipment->id,
                        'entity_type' => 'shipment',
                        'entity_id' => (int) $shipment->id,
                        'avatar' => $this->resolveNotificationIcon('shipment', $status),
                        'title' => 'Shipment #' . $shipmentId,
                        'message' => 'Shipment update for ' . $shopDomain,
                        'status' => $status !== '' ? $status : 'pending',
                        'text_html' => '<strong>Shipment #' . e((string) $shipmentId) . '</strong> - ' . e('Shipment update for ' . $shopDomain),
                        'url' => route('crm.shipping-detail', $shipment->id),
                        'created_at' => $shipment->created_at,
                    ];
                });

            return $orderNotifications
                ->concat($jobNotifications)
                ->concat($shipmentNotifications)
                ->sortByDesc('created_at')
                ->values()
                ->take($limit);
        });
    }
    /**
     * Compute unread notifications count based on user's last read timestamp
     */
    private function computeUnreadCount(?Carbon $readAt): int
    {
        $cacheKey = 'crm.unread_count.' . ($readAt ? $readAt->timestamp : 'all');

        return Cache::remember($cacheKey, now()->addSeconds(30), function () use ($readAt) {
            if (!$readAt) {
                return Order::count() + Job::count() + Shipment::count();
            }

            return Order::where('created_at', '>', $readAt)->count()
                + Job::where('created_at', '>', $readAt)->count()
                + Shipment::where('created_at', '>', $readAt)->count();
        });
    }
    /**
     * Build header notifications for the CRM dashboard
     */
    private function buildHeaderNotifications(int $limit = 5): array
    {
        $user = $this->resolveApiUser();
        $readAt = $user ? $user->notification_last_read_at : null;
        $items = $this->buildNotificationPool(max(20, $limit * 3))
            ->take($limit)
            ->map(function ($item) use ($readAt) {
                $createdAt = $item['created_at'];
                $isRead = $readAt ? $createdAt->lte($readAt) : false;
                return [
                    'id' => $item['id'],
                    'entity_type' => $item['entity_type'] ?? (str_starts_with($item['id'] ?? '', 'order_') ? 'order' : (str_starts_with($item['id'] ?? '', 'job_') ? 'job' : 'shipment')),
                    'avatar' => $item['avatar'],
                    'title' => $item['title'],
                    'message' => $item['message'],
                    'status' => $item['status'],
                    'is_read' => $isRead,
                    'text_html' => $item['text_html'],
                    'url' => $item['url'],
                    'created_at' => optional($item['created_at'])->toDateTimeString(),
                    'time_ago' => $item['created_at'] ? $item['created_at']->diffForHumans() : '',
                ];
            })
            ->values()
            ->toArray();

        return [
            'notifications' => $items,
            'unread_count' => $this->computeUnreadCount($readAt),
        ];
    }

    /**
     * Clear notification caches so new events are immediately visible to clients.
     */
    public static function clearNotificationCache(): void
    {
        try {
            if (config('cache.default') === 'database') {
                $prefix = config('cache.prefix', '');
                DB::table('cache')
                    ->where('key', 'like', $prefix . 'crm.notification%')
                    ->orWhere('key', 'like', $prefix . 'crm.unread%')
                    ->delete();
            }
        } catch (\Throwable $e) {
            // Fail silently if DB table delete fails
        }

        Cache::forget('crm.notification_pool.20');
        Cache::forget('crm.notification_pool.60');
        Cache::forget('crm.notification_pool.120');
        Cache::forget('crm.unread_count.all');
    }
    /**
     * Handle Shopify OAuth callback and exchange code for access token
     */
    private function parseReportFilters(Request $request): array
    {
        $reportsConfig = $this->getFeatures()['reports'] ?? [];
        $allowedReportTypes = $reportsConfig['available_reports'] ?? ['sales', 'fulfillment', 'inventory', 'performance'];
        if (empty($allowedReportTypes)) {
            $allowedReportTypes = ['sales', 'fulfillment', 'inventory', 'performance'];
        }

        $fromInput = (string) $request->query('from', Carbon::now()->subDays(29)->toDateString());
        $toInput = (string) $request->query('to', Carbon::now()->toDateString());

        try {
            $fromDate = Carbon::parse($fromInput)->startOfDay();
        } catch (\Throwable $e) {
            $fromDate = Carbon::now()->subDays(29)->startOfDay();
        }

        try {
            $toDate = Carbon::parse($toInput)->endOfDay();
        } catch (\Throwable $e) {
            $toDate = Carbon::now()->endOfDay();
        }

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        $reportType = strtolower((string) $request->query('report_type', $allowedReportTypes[0]));
        if (!in_array($reportType, $allowedReportTypes, true)) {
            $reportType = $allowedReportTypes[0];
        }

        $shopId = $request->query('shop_id');
        $shopId = is_numeric($shopId) ? (int) $shopId : null;
        if ($shopId !== null && !Shop::where('id', $shopId)->exists()) {
            $shopId = null;
        }

        $fulfillmentStatus = trim((string) $request->query('fulfillment_status', ''));
        $jobType = trim((string) $request->query('job_type', ''));

        return [
            'from_input' => $fromDate->toDateString(),
            'to_input' => $toDate->toDateString(),
            'from' => $fromDate,
            'to' => $toDate,
            'report_type' => $reportType,
            'allowed_report_types' => $allowedReportTypes,
            'shop_id' => $shopId,
            'fulfillment_status' => $fulfillmentStatus,
            'job_type' => $jobType,
        ];
    }
    /**
     * Build data for reports based on filters
     */
    private function buildReportsData(Request $request): array
    {
        $filters = $this->parseReportFilters($request);
        $from = $filters['from'];
        $to = $filters['to'];

        $ordersQuery = Order::query()->whereBetween('orders.created_at', [$from, $to]);
        $jobsQuery = Job::query()->whereBetween('created_at', [$from, $to]);

        if (!empty($filters['shop_id'])) {
            $ordersQuery->where('shop_id', $filters['shop_id']);
            $jobsQuery->where('shop_id', $filters['shop_id']);
        }

        if ($filters['fulfillment_status'] !== '') {
            $ordersQuery->where('fulfillment_status', $filters['fulfillment_status']);
        }

        if ($filters['job_type'] !== '') {
            $jobsQuery->where('job_type', $filters['job_type']);
        }

        $totalOrders = (clone $ordersQuery)->count();
        $totalRevenue = (float) ((clone $ordersQuery)->sum('total_price') ?? 0);

        $fulfilledOrders = (clone $ordersQuery)
            ->whereIn('fulfillment_status', ['fulfilled', 'shipped', 'delivered'])
            ->count();

        $pendingOrders = (clone $ordersQuery)
            ->where(function ($query) {
                $query->whereNull('fulfillment_status')
                    ->orWhereIn('fulfillment_status', ['new', 'pending', 'artwork_needed', 'in_production', 'processing']);
            })
            ->count();

        $exceptionOrders = (clone $ordersQuery)
            ->whereIn('fulfillment_status', ['failed', 'exception', 'cancelled'])
            ->count();

        $totalJobs = (clone $jobsQuery)->count();
        $jobsCompleted = (clone $jobsQuery)->whereIn('status', ['completed', 'shipped'])->count();
        $jobsInProgress = (clone $jobsQuery)->whereIn('status', ['pending', 'artwork_needed', 'in_production'])->count();
        $jobsFailed = (clone $jobsQuery)->whereIn('status', ['failed', 'exception', 'cancelled'])->count();

        $avgOrderValue = $totalOrders > 0 ? ($totalRevenue / $totalOrders) : 0;
        $fulfillmentRate = $totalOrders > 0 ? (($fulfilledOrders / $totalOrders) * 100) : 0;

        $ordersByStore = (clone $ordersQuery)
            ->join('shops', 'orders.shop_id', '=', 'shops.id')
            ->selectRaw("
                shops.id as shop_id,
                shops.shop_domain as shop_domain,
                COUNT(orders.id) as total_orders,
                SUM(CASE WHEN LOWER(COALESCE(orders.fulfillment_status, '')) IN ('fulfilled', 'shipped', 'delivered') THEN 1 ELSE 0 END) as fulfilled_orders,
                SUM(CASE WHEN orders.fulfillment_status IS NULL OR LOWER(orders.fulfillment_status) IN ('new', 'pending', 'artwork_needed', 'in_production', 'processing') THEN 1 ELSE 0 END) as pending_orders,
                SUM(CASE WHEN LOWER(COALESCE(orders.fulfillment_status, '')) IN ('failed', 'exception', 'cancelled') THEN 1 ELSE 0 END) as exception_orders,
                COALESCE(SUM(orders.total_price), 0) as revenue
            ")
            ->groupBy('shops.id', 'shops.shop_domain')
            ->orderByDesc('total_orders')
            ->paginate(10, ['*'], 'stores_page')
            ->appends($request->query());

        $statusDistribution = (clone $ordersQuery)
            ->selectRaw("COALESCE(NULLIF(fulfillment_status, ''), 'unknown') as label, COUNT(*) as total")
            ->groupBy('label')
            ->orderByDesc('total')
            ->get();

        $jobTypeDistribution = (clone $jobsQuery)
            ->selectRaw("COALESCE(NULLIF(job_type, ''), 'unknown') as label, COUNT(*) as total")
            ->groupBy('label')
            ->orderByDesc('total')
            ->get();

        $topStoresByRevenue = (clone $ordersQuery)
            ->join('shops', 'orders.shop_id', '=', 'shops.id')
            ->selectRaw('shops.shop_domain, COALESCE(SUM(orders.total_price), 0) as revenue, COUNT(orders.id) as total_orders')
            ->groupBy('shops.id', 'shops.shop_domain')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get();

        $timelineRaw = (clone $ordersQuery)
            ->selectRaw('DATE(created_at) as report_date, COUNT(*) as total_orders, COALESCE(SUM(total_price), 0) as revenue')
            ->groupBy('report_date')
            ->pluck('total_orders', 'report_date');

        $timelineRevenueRaw = (clone $ordersQuery)
            ->selectRaw('DATE(created_at) as report_date, COALESCE(SUM(total_price), 0) as revenue')
            ->groupBy('report_date')
            ->pluck('revenue', 'report_date');

        $daysDiff = $from->diffInDays($to);
        $timelineLabels = [];
        $timelineValues = [];
        $timelineRevenueValues = [];
        $cursor = $from->copy();
        $maxPoints = 31;

        if ($daysDiff <= $maxPoints) {
            while ($cursor->lte($to)) {
                $key = $cursor->toDateString();
                $timelineLabels[] = $cursor->format('M d');
                $timelineValues[] = (int) ($timelineRaw[$key] ?? 0);
                $timelineRevenueValues[] = (float) ($timelineRevenueRaw[$key] ?? 0);
                $cursor->addDay();
            }
        } else {
            $step = (int) ceil(($daysDiff + 1) / $maxPoints);
            while ($cursor->lte($to)) {
                $periodEnd = $cursor->copy()->addDays($step - 1)->endOfDay();
                if ($periodEnd->gt($to)) {
                    $periodEnd = $to->copy();
                }

                $bucketOrders = (clone $ordersQuery)
                    ->whereBetween('orders.created_at', [$cursor->copy()->startOfDay(), $periodEnd])
                    ->count();
                $bucketRevenue = (float) ((clone $ordersQuery)
                    ->whereBetween('orders.created_at', [$cursor->copy()->startOfDay(), $periodEnd])
                    ->sum('total_price') ?? 0);

                $timelineLabels[] = $cursor->format('M d') . ' - ' . $periodEnd->format('M d');
                $timelineValues[] = $bucketOrders;
                $timelineRevenueValues[] = $bucketRevenue;
                $cursor->addDays($step);
            }
        }

        $orderItemsQuery = OrderItem::query()
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$from, $to]);

        if (!empty($filters['shop_id'])) {
            $orderItemsQuery->where('orders.shop_id', $filters['shop_id']);
        }

        $topProducts = (clone $orderItemsQuery)
            ->selectRaw("
                COALESCE(NULLIF(order_items.sku, ''), NULLIF(order_items.title, ''), 'unknown') as sku_label,
                SUM(order_items.quantity) as total_qty,
                COALESCE(SUM(order_items.quantity * COALESCE(order_items.price, 0)), 0) as total_value
            ")
            ->groupBy('sku_label')
            ->orderByDesc('total_qty')
            ->limit(10)
            ->get();

        $productTypePerformance = (clone $orderItemsQuery)
            ->selectRaw("
                COALESCE(NULLIF(order_items.dtfta_type, ''), 'unknown') as label,
                SUM(order_items.quantity) as total_qty
            ")
            ->groupBy('label')
            ->orderByDesc('total_qty')
            ->get();

        $exceptionJobs = (clone $jobsQuery)
            ->with(['shop.partnerProfile', 'order'])
            ->whereIn('status', ['failed', 'exception', 'cancelled'])
            ->orderBy('created_at', 'desc')
            ->paginate(10, ['*'], 'exceptions_page')
            ->appends($request->query());

        return [
            'filters' => $filters,
            'metrics' => [
                'total_orders' => $totalOrders,
                'total_revenue' => $totalRevenue,
                'fulfilled_orders' => $fulfilledOrders,
                'pending_orders' => $pendingOrders,
                'exception_orders' => $exceptionOrders,
                'avg_order_value' => $avgOrderValue,
                'fulfillment_rate' => $fulfillmentRate,
                'total_jobs' => $totalJobs,
                'jobs_completed' => $jobsCompleted,
                'jobs_in_progress' => $jobsInProgress,
                'jobs_failed' => $jobsFailed,
            ],
            'ordersByStore' => $ordersByStore,
            'statusDistribution' => $statusDistribution,
            'jobTypeDistribution' => $jobTypeDistribution,
            'topStoresByRevenue' => $topStoresByRevenue,
            'timeline' => [
                'labels' => $timelineLabels,
                'orders' => $timelineValues,
                'revenue' => $timelineRevenueValues,
            ],
            'topProducts' => $topProducts,
            'productTypePerformance' => $productTypePerformance,
            'exceptionJobs' => $exceptionJobs,
            'availableShops' => Shop::orderBy('shop_domain')->get(['id', 'shop_domain']),
            'availableFulfillmentStatuses' => Order::whereNotNull('fulfillment_status')
                ->distinct()
                ->orderBy('fulfillment_status')
                ->pluck('fulfillment_status'),
            'availableJobTypes' => Job::whereNotNull('job_type')
                ->distinct()
                ->orderBy('job_type')
                ->pluck('job_type'),
        ];
    }

    /**
     * Show the dashboard.
     */
    public function dashboard(): View
    {
        $data = $this->prepareViewData();
        $data['dashboardConfig'] = $this->getFeatures()['dashboard'] ?? [];

        $today = carbon::now()->startOfDay();
        $weekStart = Carbon::now()->startOfWeek();
        $monthStart = Carbon::now()->startOfMonth();

        $data['stats'] = [
            'totalOrders' => Order::count(),
            'ordersToday' => Order::whereDate('created_at', $today)->count(),
            'ordersThisWeek' => Order::whereBetween('created_at', [$weekStart, Carbon::now()])->count(),
            'pendingJobs' => Job::where('status', 'pending')->count(),
            'inProduction' => Job::where('status', 'in_production')->count(),
            'shippedThisMonth' => Order::where('fulfillment_status', 'fulfilled')
                ->whereBetween('created_at', [$monthStart, Carbon::now()])
                ->count(),
            'exceptions' => Job::where(function ($query) {
                $query->where('status', 'failed')
                    ->orWhere('status', 'exception')
                    ->orWhere('status', 'cancelled');
            })->count(),
        ];

        $data['recentActivity'] = AdminActivityLog::with('user')
            ->orderBy('created_at', 'desc')
            ->paginate(5, ['*'], 'activity_page');

        $ordersByDay = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i);
            $count = Order::whereDate('created_at', $date)->count();
            $ordersByDay[] = [
                'label' => $date->format('M d'),
                'count' => $count
            ];
        }
        $data['ordersByDay'] = collect($ordersByDay);

        $data['ordersByShop'] = Order::selectRaw('shops.shop_domain, count(orders.id) as count')
            ->join('shops', 'orders.shop_id', '=', 'shops.id')
            ->groupBy('shops.id', 'shops.shop_domain')
            ->limit(5)
            ->get();

        $data['jobTypeDistribution'] = Job::selectRaw('job_type, count(*) as count')
            ->groupBy('job_type')
            ->get();

        return view('crm.dashboard', $data);
    }

    /**
     * Public landing / login page.
     */
    public function landing()
    {
        return view('login');
    }

    /**
     * Forgot password page.
     */
    public function forgotPassword(): View
    {
        return view('forgot-password');
    }

    /**
     * Reset password page (from email link; shows form to set new password).
     */
    public function resetPassword(): View
    {
        return view('reset-password', [
            'email' => request('email', ''),
            'token' => request('token', ''),
        ]);
    }

    /**
     * Show orders/jobs list.
     */
    public function orders(): View
    {
        $data = $this->prepareViewData();
        $data['ordersConfig'] = $this->getFeatures()['orders'] ?? [];
        $data['orderStatuses'] = $this->getStatuses()['order_statuses'] ?? [];
    
        $statuses = ['pending', 'artwork_needed', 'in_production', 'shipped', 'cancelled'];
        $allowedStatuses = [
            'new',
            'accepted',
            'pending',
            'artwork_needed',
            'in_production',
            'processing',
            'shipped',
            'cancelled',
            'failed',
            'exception',
            'billing_pending',
            'billing_required',
            'billing_issue',
            'payment_pending',
            'payment_required',
            'issue',
        ];
    
        $jobsByStatus = [];
        foreach ($statuses as $status) {
            $jobsByStatus[$status] = collect();
        }
    
        $jobsForBoard = Job::query()
            ->with(['shop.partnerProfile', 'order'])
            ->whereIn('status', $allowedStatuses)
            ->orderByDesc('created_at')
            ->get();
    
        foreach ($jobsForBoard as $job) {
            $rawStatus = strtolower((string) $job->status);
            $bucket = match (true) {
                in_array($rawStatus, ['new', 'accepted', 'pending', 'billing_pending', 'billing_required', 'billing_issue', 'payment_pending', 'payment_required', 'issue'], true) => 'pending',
                str_contains($rawStatus, 'billing') || str_contains($rawStatus, 'issue') => 'pending',
                in_array($rawStatus, ['processing', 'in_production'], true) => 'in_production',
                in_array($rawStatus, ['failed', 'exception', 'cancelled'], true) => 'cancelled',
                default => $rawStatus,
            };
    
            if (!isset($jobsByStatus[$bucket])) {
                continue;
            }
    
            $jobsByStatus[$bucket]->push($job);
        }
    
        $data['jobsByStatus'] = $jobsByStatus;
    
        $data['allJobs'] = Job::query()
            ->with(['shop.partnerProfile', 'order'])
            ->whereIn('status', $allowedStatuses)
            ->orderByDesc('created_at')
            ->paginate(15);
    
        $data['stores'] = Shop::pluck('shop_domain');
        $data['productTypes'] = Job::whereNotNull('job_type')->distinct()->pluck('job_type');
    
        return view('crm.orders', $data);
    }

    /**
     * Show job detail page.
     */
    public function jobDetail(string $jobId): View
    {
        $data = $this->prepareViewData();
        $data['jobId'] = $jobId;
        $data['orderStatuses'] = $this->getStatuses()['order_statuses'] ?? [];

        $job = Job::with('shop', 'order', 'order.orderItems')->findOrFail($jobId);
        $data['job'] = $job;

        $order = $job->order;
        $data['order'] = $order;
        $latestBillingCharge = $order
            ? BillingCharge::query()
                ->where('order_id', $order->id)
                ->where('charge_type', 'pre_fulfillment')
                ->latest('id')
                ->first()
            : null;
        $billingChargeStatus = strtolower((string) ($latestBillingCharge->status ?? ''));
        $data['billingChargeStatus'] = $billingChargeStatus !== '' ? $billingChargeStatus : null;
        $data['showRetryBilling'] = in_array($billingChargeStatus, ['pending', 'failed'], true);

        $data['orderItems'] = $order->orderItems;

        $data['activityLog'] = AdminActivityLog::where('model_type', 'Job')
            ->where('model_id', $jobId)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->paginate(10, ['*'], 'activity_page')
            ->appends(request()->query());

        return view('crm.order-detail', $data);
    }

    /**
     * Delete an order and its associated job.
     */
    public function destroyJob(Request $request, string $id)
    {
        $job = Job::with('order')->find($id);
        $order = $job ? $job->order : Order::with('jobs')->find($id);

        if (!$job && !$order) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order or job not found.',
                ], 404);
            }
            return redirect()->route('crm.orders')->with('error', 'Order or job not found.');
        }

        DB::transaction(function () use ($job, $order) {
            if ($job) {
                $job->delete();
            }
            if ($order) {
                $order->jobs()->delete();
                $order->orderItems()->delete();
                $order->shipments()->delete();
                $order->delete();
            }

            AdminActivityLog::logActivity(
                auth()->id(),
                'Deleted order/job' . ($job ? ' #' . $job->id : '') . ($order ? ' (Order #' . $order->id . ')' : ''),
                'Job',
                $job?->id ?? $order?->id,
                [
                    'job_id' => $job?->id,
                    'order_id' => $order?->id,
                    'shopify_order_id' => $order?->shopify_order_id,
                ]
            );
        });

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Order and job deleted successfully.',
            ]);
        }

        return redirect()->route('crm.orders')->with('success', 'Order and job deleted successfully.');
    }

    /**
     * Show shipping & fulfillment page.
     */
    public function shipping(): View
    {
        $data = $this->prepareViewData();
        $data['shippingConfig'] = $this->getFeatures()['shipping'] ?? [];
        $data['shipmentStatuses'] = $this->getStatuses()['shipment_statuses'] ?? [];
        $data['ordersForShipping'] = Order::with('shop')->orderBy('created_at', 'desc')->limit(100)->get();
        $data['shopsForShipping'] = Shop::orderBy('shop_domain')->get();
        $data['servicesForShipping'] = FulfillmentService::orderBy('name')->get();
        $data['profilesForShipping'] = PartnerProfile::get()->keyBy('shop_id');
        $data['recentShipments'] = Shipment::with(['order', 'shop'])
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();
        return view('crm.shipping', $data);
    }

    /**
     * Show shipment detail page.
     */
    public function shippingDetail(string $shipmentId): View
    {
        $data = $this->prepareViewData();
        $data['shippingConfig'] = $this->getFeatures()['shipping'] ?? [];
        $data['shipmentStatuses'] = $this->getStatuses()['shipment_statuses'] ?? [];

        $shipment = Shipment::with(['order.shop', 'shop', 'fulfillmentService', 'job'])->findOrFail($shipmentId);
        $data['shipment'] = $shipment;
        $data['shopProfile'] = $shipment->shop_id
            ? PartnerProfile::where('shop_id', $shipment->shop_id)->first()
            : null;

        return view('crm.shipping-detail', $data);
    }

    /**
     * Show stores & partners page.
     */
    public function stores(Request $request): View
    {
        $data = $this->prepareViewData();
        $data['storesConfig'] = $this->getFeatures()['stores'] ?? [];

        $statusOptions = $this->getStoreStatusOptions();
        $perPage = (int) ($request->integer('per_page') ?: ($data['storesConfig']['items_per_page'] ?? 10));
        $perPage = max(5, min($perPage, 100));

        $query = Shop::query()
            ->with('partnerProfile')
            ->withCount([
                'orders as total_orders_count',
                'jobs as pending_jobs_count' => function ($jobQuery) {
                    $jobQuery->whereIn('status', ['pending', 'artwork_needed', 'in_production']);
                },
            ]);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('shop_domain', 'like', '%' . $search . '%')
                    ->orWhereHas('partnerProfile', function ($profileQuery) use ($search) {
                        $profileQuery->where('brand_name', 'like', '%' . $search . '%')
                            ->orWhere('support_email', 'like', '%' . $search . '%');
                    });
            });
        }

        $statusFilter = strtolower((string) $request->query('status', 'all'));
        if (in_array($statusFilter, $statusOptions, true)) {
            $query->where('status', $statusFilter);
        } else {
            $statusFilter = 'all';
        }

        $sortBy = (string) $request->query('sort_by', 'created_at');
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc'));
        $sortDir = $sortDir === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['created_at', 'shop_domain', 'status', 'installed_at'];
        if (!in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'created_at';
        }
        $query->orderBy($sortBy, $sortDir);

        $stores = $query
            ->paginate($perPage)
            ->appends($request->query());

        $data['stores'] = $stores;
        $data['storeStatusOptions'] = $statusOptions;
        $data['filters'] = [
            'search' => $search,
            'status' => $statusFilter,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
            'per_page' => $perPage,
        ];

        return view('crm.stores', $data);
    }

    /**
     * Show products management page.
     */
    public function products(Request $request): View
    {
        $data = $this->prepareViewData();
        $data['productsConfig'] = $this->getFeatures()['products'] ?? [];
    
        $statusOptions = $this->getProductStatusOptions();
        $perPage = (int) ($request->integer('per_page') ?: ($data['productsConfig']['items_per_page'] ?? 10));
        $perPage = max(5, min($perPage, 100));
    
        $query = Product::query()
            ->with(['variants', 'printAreas']);
    
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('title', 'like', '%' . $search . '%')
                    ->orWhere('brand', 'like', '%' . $search . '%')
                    ->orWhere('model_code', 'like', '%' . $search . '%')
                    ->orWhere('category', 'like', '%' . $search . '%')
                    ->orWhereHas('variants', function ($variantQuery) use ($search) {
                        $variantQuery->where('sku', 'like', '%' . $search . '%')
                            ->orWhere('color', 'like', '%' . $search . '%')
                            ->orWhere('size', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('printAreas', function ($printAreaQuery) use ($search) {
                        $printAreaQuery->where('title', 'like', '%' . $search . '%');
                    });
            });
        }
    
        $statusFilter = strtolower((string) $request->query('status', 'all'));
        if (in_array($statusFilter, $statusOptions, true)) {
            $query->where('status', $statusFilter);
        } else {
            $statusFilter = 'all';
        }
    
        $sortBy = (string) $request->query('sort_by', 'created_at');
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['created_at', 'title', 'status', 'brand', 'category', 'model_code'];
        if (!in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'created_at';
        }
    
        $products = $query
            ->orderBy($sortBy, $sortDir)
            ->paginate($perPage)
            ->appends($request->query());
    
        $data['products'] = $products;
        $data['productStatusOptions'] = $statusOptions;
        $data['filters'] = [
            'search' => $search,
            'status' => $statusFilter,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
            'per_page' => $perPage,
        ];
    
        return view('crm.products-index', $data);
    }

    /**
     * Show add product page.
     */
    public function createProduct(): View
    {
        $data = $this->prepareViewData();
        $data['printAreas'] = PrintArea::where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('title')
            ->get();
    
        $data['productStatusOptions'] = $this->getProductStatusOptions();
        $data['productCategoryOptions'] = $this->getProductCategoryOptions();
        $data['colorRows'] = $this->prepareColorRowsForForm(null, old('colors'));
        $data['defaultSizes'] = config('dtfta.sizes');
    
        return view('crm.products-add', $data);
    }

    /**
     * Show edit product page.
     */
    public function editProduct(string $productId): View
    {
        $data = $this->prepareViewData();
        $data['product'] = Product::with([
            'variants' => fn ($query) => $query->orderBy('id'),
            'printAreas',
        ])->findOrFail($productId);
        $data['printAreas'] = PrintArea::where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('title')
            ->get();
    
        $data['productStatusOptions'] = $this->getProductStatusOptions();
        $data['productCategoryOptions'] = $this->getProductCategoryOptions();
        $data['selectedColors'] = $data['product']->variants->pluck('color')->unique()->values();
        $savedSizeOrder = collect($data['product']->size_order)
            ->filter()
            ->values();
        $data['selectedSizes'] = $savedSizeOrder->isNotEmpty()
            ? $savedSizeOrder
            : $data['product']->variants->pluck('size')->unique()->values();
        $data['colorRows'] = $this->prepareColorRowsForForm($data['product'], old('colors'));
    
        return view('crm.products-edit', $data);
    }

    private function getProductCategoryOptions(): array
    {
        return ProductCategory::query()
            ->orderBy('name')
            ->pluck('name')
            ->merge(Product::query()
                ->whereNotNull('category')
                ->where('category', '<>', '')
                ->distinct()
                ->orderBy('category')
                ->pluck('category'))
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Show product detail page.
     */
    public function viewProduct(string $productId): View
    {
        $data = $this->prepareViewData();
        $data['product'] = Product::with(['variants', 'printAreas'])->findOrFail($productId);
        $data['printAreas'] = PrintArea::where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('title')
            ->get();

        return view('crm.products-view', $data);
    }

    public function bulkMockupImport(Request $request): View
    {
        $data = $this->prepareViewData();
        $data['products'] = Product::orderBy('title')->get(['id', 'title']);
        $data['selectedProduct'] = null;
        $data['importProductData'] = null;

        if ($request->filled('product_id')) {
            $product = Product::with([
                'variants' => fn ($query) => $query->orderBy('id'),
            ])->find($request->input('product_id'));
            if ($product) {
                $data['selectedProduct'] = $product;
                $mockups = is_array($product->color_mockups) ? $product->color_mockups : [];
                $variantColorsByKey = $product->variants
                    ->pluck('color')
                    ->filter()
                    ->unique()
                    ->groupBy(fn (string $color) => $this->resolveColorKey($color));
                $colorsByKey = $variantColorsByKey;
                $mockupsByColorKey = [];
                foreach ($mockups as $mockupKey => $entry) {
                    $name = trim((string) ($entry['name'] ?? $mockupKey));
                    $key = $name !== '' ? $this->resolveColorKey($name) : '';
                    if ($key === '') {
                        continue;
                    }

                    $mockupsByColorKey[$key] = $entry;
                    if (!$colorsByKey->has($key)) {
                        $colorsByKey->put($key, collect([$name]));
                    }
                }

                $data['importProductData'] = [
                    'id' => $product->id,
                    'title' => $product->title,
                    'price' => $product->price,
                    'sizes' => collect($product->size_order ?: $product->variants->pluck('size'))
                        ->filter()
                        ->unique(fn ($size) => mb_strtolower((string) $size))
                        ->values(),
                    'colors' => $colorsByKey->map(function ($names, $key) use ($mockupsByColorKey, $variantColorsByKey) {
                        $name = (string) $names->first();
                        $entry = $mockupsByColorKey[$key] ?? [];
                        $slots = [];

                        foreach ($this->colorMockupPlacements() as $placement) {
                            $slots[$placement] = !empty($entry[$placement]);
                        }

                        return [
                            'name' => $name,
                            'key' => (string) $key,
                            'ambiguous' => $names->count() > 1,
                            'hasVariants' => $variantColorsByKey->has($key),
                            'slots' => $slots,
                        ];
                    })->values(),
                ];
            }
        }

        return view('crm.products-mockup-import', $data);
    }

    public function saveBulkMockupImport(Request $request, string $productId): JsonResponse
    {
        $validated = $request->validate([
            'files' => 'required|array|min:1|max:500',
            'files.*' => 'required|image|mimes:png,jpg,jpeg,webp,gif|max:10240',
            'mappings' => 'required|string|max:200000',
        ]);

        try {
            $mappings = json_decode($validated['mappings'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'mappings' => 'The mockup mapping data is invalid. Preview the ZIP again before applying it.',
            ]);
        }

        $files = array_values($request->file('files', []));
        if (!is_array($mappings) || !array_is_list($mappings) || count($mappings) !== count($files)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'mappings' => 'Each selected mockup must have exactly one mapping.',
            ]);
        }

        $normalizedMappings = [];
        $mappingSlots = [];
        $colorNamesByKey = [];

        foreach ($mappings as $index => $mapping) {
            if (!is_array($mapping)
                || !isset($mapping['color'], $mapping['placement'])
                || !is_string($mapping['color'])
                || !is_string($mapping['placement'])
                || trim($mapping['color']) === ''
                || mb_strlen(trim($mapping['color'])) > 100
                || !in_array($mapping['placement'], $this->colorMockupPlacements(), true)
                || !in_array($mapping['replace'] ?? false, [true, false, 0, 1, '0', '1'], true)
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'mappings' => 'A mockup mapping is invalid. Review the color and placement selections.',
                ]);
            }

            $color = trim($mapping['color']);
            $key = $this->resolveColorKey($color);
            $slotKey = $key . '|' . $mapping['placement'];

            if ($key === '' || isset($mappingSlots[$slotKey])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'mappings' => 'There are duplicate color and placement mappings. Resolve the duplicate before applying.',
                ]);
            }

            $mappingSlots[$slotKey] = true;
            $colorNamesByKey[$key][strtolower($color)] = $color;
            $normalizedMappings[] = [
                'file_index' => $index,
                'color' => $color,
                'key' => $key,
                'placement' => $mapping['placement'],
                'replace' => in_array($mapping['replace'] ?? false, [true, 1, '1'], true),
            ];
        }

        foreach ($colorNamesByKey as $names) {
            if (count($names) > 1) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'mappings' => 'Two imported color names resolve to the same color key. Use one consistent color name.',
                ]);
            }
        }

        $storedPaths = [];
        $pathsToDelete = [];
        $savedImageCount = 0;
        $skippedImageCount = 0;
        $createdVariantCount = 0;

        try {
            DB::transaction(function () use (
                $productId,
                $files,
                $normalizedMappings,
                &$storedPaths,
                &$pathsToDelete,
                &$savedImageCount,
                &$skippedImageCount,
                &$createdVariantCount
            ) {
                $product = Product::with('variants')->lockForUpdate()->findOrFail($productId);
                $existingColorsByKey = $product->variants
                    ->filter(fn (ProductVariant $variant) => trim((string) $variant->color) !== '')
                    ->groupBy(fn (ProductVariant $variant) => $this->resolveColorKey((string) $variant->color));

                foreach ($existingColorsByKey as $key => $variants) {
                    if ($variants->pluck('color')->map(fn ($name) => strtolower(trim((string) $name)))->unique()->count() > 1) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'product_id' => 'This product has duplicate existing color keys. Resolve them before importing mockups.',
                        ]);
                    }
                }

                $mockups = is_array($product->color_mockups) ? $product->color_mockups : [];
                $activeMappings = [];
                $newColors = [];

                foreach ($normalizedMappings as $mapping) {
                    $existingVariants = $existingColorsByKey->get($mapping['key']);
                    $colorName = $existingVariants
                        ? (string) $existingVariants->first()->color
                        : $mapping['color'];
                    $entry = $mockups[$mapping['key']] ?? [];
                    $occupied = !empty($entry[$mapping['placement']]);

                    if ($occupied && !$mapping['replace']) {
                        $skippedImageCount++;
                        continue;
                    }

                    $mapping['color'] = $colorName;
                    $mapping['old_path'] = $entry[$mapping['placement']] ?? null;
                    $activeMappings[] = $mapping;
                    if (!$existingVariants) {
                        $newColors[$mapping['key']] = $colorName;
                    }
                }

                if ($activeMappings === []) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'files' => 'Every selected image matches an occupied slot. Choose replacement for at least one image.',
                    ]);
                }

                foreach ($activeMappings as $mapping) {
                    $file = $files[$mapping['file_index']] ?? null;
                    if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'files' => 'A selected mockup could not be uploaded. Please select the ZIP and preview it again.',
                        ]);
                    }

                    $path = $this->storeImportedColorMockupFile(
                        $file,
                        $product,
                        $mapping['key'],
                        $mapping['placement']
                    );
                    $storedPaths[] = $path;

                    if ($mapping['old_path']) {
                        $pathsToDelete[] = $mapping['old_path'];
                    }

                    $entry = $mockups[$mapping['key']] ?? [
                        'name' => $mapping['color'],
                        'hex' => '#e2e8f0',
                    ];
                    $entry['name'] = $mapping['color'];
                    $entry['hex'] = (string) ($entry['hex'] ?? '#e2e8f0');
                    $entry[$mapping['placement']] = $path;
                    $mockups[$mapping['key']] = $entry;
                    $savedImageCount++;
                }

                $product->update(['color_mockups' => $mockups]);

                $sizes = collect($product->size_order ?: $product->variants->pluck('size'))
                    ->filter()
                    ->unique(fn ($size) => mb_strtolower((string) $size))
                    ->values();
                foreach ($newColors as $color) {
                    foreach ($sizes as $size) {
                        $product->variants()->create([
                            'sku' => $this->generateProductVariantSku($product, $color, (string) $size),
                            'color' => $color,
                            'size' => $size,
                            'price' => $product->price,
                            'is_active' => true,
                        ]);
                        $createdVariantCount++;
                    }
                }
            });
        } catch (\Throwable $exception) {
            foreach ($storedPaths as $path) {
                $this->deleteColorMockupPath($path);
            }
            throw $exception;
        }

        foreach (array_unique($pathsToDelete) as $path) {
            $this->deleteColorMockupPath((string) $path);
        }

        AdminActivityLog::logActivity(
            auth()->id(),
            'Imported Product Mockups',
            'Product',
            (int) $productId
        );

        return response()->json([
            'message' => 'Mockups imported successfully.',
            'saved_images' => $savedImageCount,
            'skipped_existing' => $skippedImageCount,
            'created_variants' => $createdVariantCount,
        ]);
    }

    /**
     * Create product from CRM page.
     */
    public function storeProduct(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'brand' => 'nullable|string|max:255',
            'model_code' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'required|in:active,draft,archived,inactive',
            'price' => 'required|numeric|min:0',
    
            'images' => 'nullable|array',
            'images.*' => 'nullable|string|max:5120',
            'showcase_image_file' => 'nullable|image|max:10240',
            'showcase_image_url' => 'nullable|url|max:1000',

            'colors' => 'required|array|min:1',
            'colors.*' => 'required|string|max:100',
    
            'sizes' => 'required|array|min:1',
            'sizes.*' => 'required|string|max:100',
    
            'print_area_ids' => 'nullable|array',
            'print_area_ids.*' => 'integer|exists:print_areas,id',

            'color_hex' => 'nullable|array',
            'color_hex.*' => 'nullable|string|max:20',
        ] + $this->colorMockupValidationRules());
    
        $product = null;
        $storedMockupPaths = [];

        $saveProduct = function () use ($request, $validated, &$product, &$storedMockupPaths) {
            $imagesData = is_array($validated['images'] ?? null) ? $validated['images'] : [];

            if ($request->hasFile('showcase_image_file')) {
                $file = $request->file('showcase_image_file');
                $disk = (string) config('filesystems.default', 'public');
                $ext = $file->getClientOriginalExtension() ?: 'png';
                $filename = 'showcase_' . time() . '_' . Str::lower(Str::random(8)) . '.' . $ext;
                $path = $file->storeAs('products/showcase', $filename, $disk);
                if ($path) {
                    $imagesData['showcase_image_path'] = $path;
                    $imagesData['showcase_image_url'] = Storage::disk($disk)->url($path);
                }
            } elseif ($request->filled('showcase_image_url')) {
                $imagesData['showcase_image_url'] = trim((string) $request->input('showcase_image_url'));
            }

            $product = Product::create([
                'title' => $validated['title'],
                'brand' => $validated['brand'] ?? null,
                'model_code' => $validated['model_code'] ?? null,
                'category' => $validated['category'] ?? null,
                'description' => $validated['description'] ?? null,
                'status' => $validated['status'],
                'price' => $validated['price'],
                'images' => !empty($imagesData) ? $imagesData : null,
            ]);

            $colors = collect($validated['colors'])
                ->map(fn ($color) => trim($color))
                ->filter()
                ->unique(fn ($color) => $this->resolveColorKey($color))
                ->values();

            $sizes = collect($validated['sizes'])
                ->map(fn ($size) => trim($size))
                ->filter()
                ->unique(fn ($size) => mb_strtolower($size))
                ->values();
            $product->update(['size_order' => $sizes->all()]);

            foreach ($colors as $color) {
                foreach ($sizes as $size) {
                    $product->variants()->create([
                        'sku' => $this->generateProductVariantSku($product, $color, $size),
                        'color' => $color,
                        'size' => $size,
                        'price' => $validated['price'],
                        'is_active' => true,
                    ]);
                }
            }

            $product->printAreas()->sync($validated['print_area_ids'] ?? []);

            $product->update([
                'color_mockups' => $this->syncColorMockups($product, $request, $storedMockupPaths),
            ]);
        };

        try {
            DB::transaction($saveProduct);
        } catch (\Throwable $exception) {
            foreach ($storedMockupPaths as $path) {
                $this->deleteColorMockupPath($path);
            }

            throw $exception;
        }
    
        AdminActivityLog::logActivity(
            auth()->id(),
            'Created Product',
            'Product',
            $product->id
        );
    
        return redirect()
            ->route('crm.products')
            ->with('success', 'Product created successfully.');
    }

    /**
     * Update product from CRM page.
     */
    public function updateProduct(Request $request, string $productId): RedirectResponse
    {
        $product = Product::with(['variants', 'printAreas'])->findOrFail($productId);
    
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'brand' => 'nullable|string|max:255',
            'model_code' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'required|in:active,draft,archived,inactive',
            'price' => 'required|numeric|min:0',
    
            'images' => 'nullable|array',
            'images.*' => 'nullable|string|max:5120',
            'showcase_image_file' => 'nullable|image|max:10240',
            'showcase_image_url' => 'nullable|url|max:1000',
            'remove_showcase_image' => 'nullable|boolean',

            'colors' => 'required|array|min:1',
            'colors.*' => 'required|string|max:100',
    
            'sizes' => 'required|array|min:1',
            'sizes.*' => 'required|string|max:100',
            'variant_prices' => 'nullable|array',
            'variant_prices.*' => 'nullable|numeric|min:0',
    
            'print_area_ids' => 'nullable|array',
            'print_area_ids.*' => 'integer|exists:print_areas,id',

            'color_hex' => 'nullable|array',
            'color_hex.*' => 'nullable|string|max:20',
        ] + $this->colorMockupValidationRules());
    
        $productId = $product->id;
        $previousMockups = [];
        $storedMockupPaths = [];

        $saveProduct = function () use (
            $request,
            $validated,
            $productId,
            &$product,
            &$previousMockups,
            &$storedMockupPaths
        ) {
            $product = Product::with(['variants', 'printAreas'])
                ->lockForUpdate()
                ->findOrFail($productId);
            $previousMockups = is_array($product->color_mockups) ? $product->color_mockups : [];

            $existingImages = is_array($product->images) ? $product->images : [];
            $imagesData = is_array($validated['images'] ?? null) ? $validated['images'] : [];

            if ($request->boolean('remove_showcase_image')) {
                if (!empty($existingImages['showcase_image_path'])) {
                    $disk = (string) config('filesystems.default', 'public');
                    Storage::disk($disk)->delete($existingImages['showcase_image_path']);
                }
                unset($imagesData['showcase_image_url'], $imagesData['showcase_image_path']);
            } elseif ($request->hasFile('showcase_image_file')) {
                if (!empty($existingImages['showcase_image_path'])) {
                    $disk = (string) config('filesystems.default', 'public');
                    Storage::disk($disk)->delete($existingImages['showcase_image_path']);
                }
                $file = $request->file('showcase_image_file');
                $disk = (string) config('filesystems.default', 'public');
                $ext = $file->getClientOriginalExtension() ?: 'png';
                $filename = 'showcase_' . time() . '_' . Str::lower(Str::random(8)) . '.' . $ext;
                $path = $file->storeAs('products/showcase', $filename, $disk);
                if ($path) {
                    $imagesData['showcase_image_path'] = $path;
                    $imagesData['showcase_image_url'] = Storage::disk($disk)->url($path);
                }
            } elseif ($request->filled('showcase_image_url')) {
                if (!empty($existingImages['showcase_image_path'])) {
                    $disk = (string) config('filesystems.default', 'public');
                    Storage::disk($disk)->delete($existingImages['showcase_image_path']);
                }
                $imagesData['showcase_image_url'] = trim((string) $request->input('showcase_image_url'));
                unset($imagesData['showcase_image_path']);
            } else {
                if (!empty($existingImages['showcase_image_url'])) {
                    $imagesData['showcase_image_url'] = $existingImages['showcase_image_url'];
                }
                if (!empty($existingImages['showcase_image_path'])) {
                    $imagesData['showcase_image_path'] = $existingImages['showcase_image_path'];
                }
            }

            $product->update([
                'title' => $validated['title'],
                'brand' => $validated['brand'] ?? null,
                'model_code' => $validated['model_code'] ?? null,
                'category' => $validated['category'] ?? null,
                'description' => $validated['description'] ?? null,
                'status' => $validated['status'],
                'price' => $validated['price'],
                'images' => !empty($imagesData) ? $imagesData : null,
            ]);

            $colors = collect($validated['colors'])
                ->map(fn ($color) => trim($color))
                ->filter()
                ->unique(fn ($color) => $this->resolveColorKey($color))
                ->values();

            $sizes = collect($validated['sizes'])
                ->map(fn ($size) => trim($size))
                ->filter()
                ->unique(fn ($size) => mb_strtolower($size))
                ->values();
            $product->update(['size_order' => $sizes->all()]);

            $desiredCombinations = [];

            foreach ($colors as $color) {
                foreach ($sizes as $size) {
                    $desiredCombinations[] = [
                        'color' => $color,
                        'size' => $size,
                    ];
                }
            }

            $existingVariants = $product->variants->keyBy(function ($variant) {
                return $this->productVariantCombinationKey($variant->color, $variant->size);
            });

            $keptVariantIds = [];

            foreach ($desiredCombinations as $combo) {
                $key = $this->productVariantCombinationKey($combo['color'], $combo['size']);

                if ($existingVariants->has($key)) {
                    $variant = $existingVariants->get($key);
                    $variantPrice = data_get($validated, 'variant_prices.' . $variant->id);
                    $variant->update([
                        'is_active' => true,
                        'price' => $variantPrice !== null ? $variantPrice : ($variant->price ?? $validated['price']),
                    ]);
                } else {
                    $variant = $product->variants()->create([
                        'sku' => $this->generateProductVariantSku($product, $combo['color'], $combo['size']),
                        'color' => $combo['color'],
                        'size' => $combo['size'],
                        'price' => $validated['price'],
                        'is_active' => true,
                    ]);
                }

                $keptVariantIds[] = $variant->id;
            }

            $product->variants()
                ->whereNotIn('id', $keptVariantIds)
                ->delete();

            $product->printAreas()->sync($validated['print_area_ids'] ?? []);

            $product->update([
                'color_mockups' => $this->syncColorMockups($product, $request, $storedMockupPaths),
            ]);
        };

        try {
            DB::transaction($saveProduct);
        } catch (\Throwable $exception) {
            foreach ($storedMockupPaths as $path) {
                $this->deleteColorMockupPath($path);
            }

            throw $exception;
        }

        $this->deleteUnreferencedColorMockupFiles(
            $previousMockups,
            is_array($product->color_mockups) ? $product->color_mockups : []
        );
    
        AdminActivityLog::logActivity(
            auth()->id(),
            'Updated Product',
            'Product',
            $product->id
        );
    
        return redirect()
            ->route('crm.products')
            ->with('success', 'Product updated successfully.');
    }

    /**
     * Stable key for color_mockups JSON (not stored on variants).
     */
    private function resolveColorKey(string $colorName): string
    {
        $normalized = strtolower(trim($colorName));

        $commonColors = collect(config('dtfta.common_colors', []));
        $match = $commonColors->first(function ($item) use ($normalized) {
            return strtolower(trim((string) ($item['name'] ?? ''))) === $normalized;
        });

        if (is_array($match) && !empty($match['code'])) {
            return Str::lower(trim((string) $match['code']));
        }

        return Str::slug($colorName);
    }

    private function productVariantCombinationKey(string $color, string $size): string
    {
        return $this->resolveColorKey($color) . '|' . mb_strtolower(trim($size));
    }

    /**
     * @return list<string>
     */
    private function colorMockupPlacements(): array
    {
        return ['front', 'back', 'left_sleeve', 'right_sleeve'];
    }

    private function colorMockupFieldBase(string $placement): string
    {
        return match ($placement) {
            'back' => 'color_back',
            'left_sleeve' => 'color_left_sleeve',
            'right_sleeve' => 'color_right_sleeve',
            default => 'color_front',
        };
    }

    /**
     * @return array<string, string>
     */
    private function colorMockupValidationRules(): array
    {
        $rules = [];

        foreach ($this->colorMockupPlacements() as $placement) {
            $fieldBase = $this->colorMockupFieldBase($placement);
            $rules[$fieldBase] = 'nullable|array';
            $rules["{$fieldBase}.*"] = 'nullable|image|max:10240';
            $rules["{$fieldBase}_existing"] = 'nullable|array';
            $rules["{$fieldBase}_existing.*"] = 'nullable|string|max:5120';
            $rules["{$fieldBase}_remove"] = 'nullable|array';
            $rules["{$fieldBase}_remove.*"] = 'nullable|string|max:10';
            $rules["{$fieldBase}_filename"] = 'nullable|array';
            $rules["{$fieldBase}_filename.*"] = 'nullable|string|max:120';
        }

        return $rules;
    }

    /**
     * @return array<int, array{name: string, hex: string, front: ?string, back: ?string, left_sleeve: ?string, right_sleeve: ?string}>
     */
    private function prepareColorRowsForForm(?Product $product, $oldColors = null): array
    {
        $mockups = ($product && is_array($product->color_mockups)) ? $product->color_mockups : [];

        if ($oldColors === null) {
            $names = $product
                ? $product->variants->pluck('color')->unique()->filter()->values()->all()
                : [''];
        } else {
            $names = is_array($oldColors) ? $oldColors : [''];
        }

        if ($names === []) {
            $names = [''];
        }

        $rows = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            $key = $name !== '' ? $this->resolveColorKey($name) : '';
            $entry = $key !== '' ? ($mockups[$key] ?? []) : [];

            $rows[] = [
                'name' => $name,
                'hex' => (string) ($entry['hex'] ?? '#e2e8f0'),
                'front' => $entry['front'] ?? null,
                'back' => $entry['back'] ?? null,
                'left_sleeve' => $entry['left_sleeve'] ?? null,
                'right_sleeve' => $entry['right_sleeve'] ?? null,
            ];
        }

        return $rows;
    }

    private function colorMockupStorageDisk(): string
    {
        return (string) config('filesystems.default', 's3');
    }

    private function colorMockupRelativePath(
        int $productId,
        string $colorKey,
        string $storedFilename
    ): string {
        return sprintf(
            'assets/customizer/product/%d/%s/%s',
            $productId,
            $colorKey,
            ltrim($storedFilename, '/')
        );
    }

    private function buildColorMockupStoredFilename(
        string $placement,
        ?string $requestedFilename,
        \Illuminate\Http\UploadedFile $file
    ): string {
        $ext = $this->resolveColorMockupExtension($file);
        $contentHash = hash('sha256', $file->get());
        $base = trim((string) $requestedFilename);

        if ($base === '') {
            $base = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        }

        $base = preg_replace('/\.(png|jpe?g|webp|gif)$/i', '', $base) ?? $base;
        $base = Str::slug($base, '_');

        if ($base === '') {
            $base = (string) time();
        }

        return $placement.'_'.$base.'_'.$contentHash.'.'.$ext;
    }

    private function resolveColorMockupExtension(\Illuminate\Http\UploadedFile $file): string
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $allowed = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

        if (!in_array($ext, $allowed, true)) {
            return 'png';
        }

        return $ext === 'jpeg' ? 'jpg' : $ext;
    }

    private function storeColorMockupFile(
        \Illuminate\Http\UploadedFile $file,
        Product $product,
        string $colorKey,
        string $placement,
        ?string $requestedFilename = null
    ): string {
        $disk = $this->colorMockupStorageDisk();
        $storedFilename = $this->buildColorMockupStoredFilename($placement, $requestedFilename, $file);
        $relativePath = $this->colorMockupRelativePath(
            $product->id,
            $colorKey,
            $storedFilename
        );

        // Match frontend artwork uploads: default disk, no public ACL (bucket uses policy + CloudFront).
        $stored = $file->storeAs(
            dirname($relativePath),
            basename($relativePath),
            $disk
        );

        if ($stored === false) {
            throw new \RuntimeException("Unable to store color mockup at {$relativePath}");
        }

        return $stored;
    }

    private function storeImportedColorMockupFile(
        \Illuminate\Http\UploadedFile $file,
        Product $product,
        string $colorKey,
        string $placement
    ): string {
        $extension = match (strtolower((string) $file->getMimeType())) {
            'image/png', 'image/x-png' => 'png',
            'image/jpeg', 'image/pjpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => throw \Illuminate\Validation\ValidationException::withMessages([
                'files' => 'Only PNG, JPEG, WebP, or GIF mockups can be imported.',
            ]),
        };
        $baseName = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), '_');
        $storedFilename = $placement . '_' . ($baseName ?: 'mockup') . '_' . Str::lower(Str::random(10)) . '.' . $extension;
        $relativePath = $this->colorMockupRelativePath($product->id, $colorKey, $storedFilename);
        $stored = $file->storeAs(dirname($relativePath), basename($relativePath), $this->colorMockupStorageDisk());

        if ($stored === false) {
            throw new \RuntimeException("Unable to store imported color mockup at {$relativePath}");
        }

        return $stored;
    }

    private function deleteColorMockupPath(?string $path): void
    {
        if ($path === null || trim($path) === '') {
            return;
        }

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'products/')) {
            try {
                Storage::disk('public')->delete($path);
            } catch (\Throwable $e) {
                Log::warning('Failed to delete legacy color mockup from public disk', [
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        $disk = $this->colorMockupStorageDisk();

        try {
            Storage::disk($disk)->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Failed to delete color mockup from storage', [
                'disk' => $disk,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function colorMockupPathMatchesFile(
        \Illuminate\Http\UploadedFile $file,
        ?string $path
    ): bool {
        if ($path === null || trim($path) === '') {
            return false;
        }

        $path = ltrim($path, '/');
        $disk = str_starts_with($path, 'products/')
            ? 'public'
            : $this->colorMockupStorageDisk();
        $storage = Storage::disk($disk);

        if (!$storage->exists($path)) {
            return false;
        }

        $stream = $storage->readStream($path);
        if (!is_resource($stream)) {
            throw new \RuntimeException("Unable to read existing color mockup at {$path}");
        }

        try {
            $context = hash_init('sha256');
            if (hash_update_stream($context, $stream) === false) {
                throw new \RuntimeException("Unable to hash existing color mockup at {$path}");
            }

            return hash_equals(hash_final($context), hash('sha256', $file->get()));
        } finally {
            fclose($stream);
        }
    }

    /**
     * Delete replaced or removed files only after commit and only when no slot still references them.
     *
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $current
     */
    private function deleteUnreferencedColorMockupFiles(array $previous, array $current): void
    {
        $referencedPaths = [];
        foreach ($current as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            foreach ($this->colorMockupPlacements() as $placement) {
                $path = $entry[$placement] ?? null;
                if (is_string($path) && trim($path) !== '') {
                    $referencedPaths[ltrim($path, '/')] = true;
                }
            }
        }

        $oldPaths = [];
        foreach ($previous as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            foreach ($this->colorMockupPlacements() as $placement) {
                $path = $entry[$placement] ?? null;
                if (is_string($path) && trim($path) !== '') {
                    $oldPaths[ltrim($path, '/')] = true;
                }
            }
        }

        foreach (array_keys($oldPaths) as $path) {
            if (!isset($referencedPaths[$path])) {
                $this->deleteColorMockupPath($path);
            }
        }
    }

    private function isTruthyFormFlag(mixed $value): bool
    {
        return in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
    }

    private function hasUploadedColorMockupFile(mixed $file): bool
    {
        return $file instanceof \Illuminate\Http\UploadedFile && $file->isValid();
    }

    /**
     * @return array<string, array{name: string, hex: string, front?: string, back?: string, left_sleeve?: string, right_sleeve?: string}>
     */
    private function syncColorMockups(Product $product, Request $request, array &$storedPaths): array
    {
        $existing = is_array($product->color_mockups) ? $product->color_mockups : [];
        $newMockups = [];
        $seenColorKeys = [];

        $colorNames = array_values((array) $request->input('colors', []));
        $hexInputs = (array) $request->input('color_hex', []);

        foreach ($colorNames as $index => $colorName) {
            $colorName = trim((string) $colorName);
            if ($colorName === '') {
                continue;
            }

            $key = $this->resolveColorKey($colorName);
            if ($key === '' || isset($seenColorKeys[$key])) {
                continue;
            }
            $seenColorKeys[$key] = true;
            $prev = $newMockups[$key] ?? $existing[$key] ?? [];

            $entry = [
                'name' => $colorName,
                'hex' => trim((string) ($hexInputs[$index] ?? $prev['hex'] ?? '')),
            ];

            foreach ($this->colorMockupPlacements() as $placement) {
                $fieldBase = $this->colorMockupFieldBase($placement);
                $placementExisting = (array) $request->input("{$fieldBase}_existing", []);
                $placementRemove = (array) $request->input("{$fieldBase}_remove", []);
                $placementFilenames = (array) $request->input("{$fieldBase}_filename", []);
                $placementFiles = (array) $request->file($fieldBase, []);

                if ($this->hasUploadedColorMockupFile($placementFiles[$index] ?? null)) {
                    $file = $placementFiles[$index];
                    if ($this->colorMockupPathMatchesFile($file, $prev[$placement] ?? null)) {
                        $entry[$placement] = (string) $prev[$placement];
                        continue;
                    }

                    $path = $this->storeColorMockupFile(
                        $file,
                        $product,
                        $key,
                        $placement,
                        $placementFilenames[$index] ?? null
                    );
                    $storedPaths[] = $path;
                    $entry[$placement] = $path;
                } elseif ($this->isTruthyFormFlag($placementRemove[$index] ?? null)) {
                    continue;
                } elseif (!empty($placementExisting[$index])) {
                    $entry[$placement] = ltrim((string) $placementExisting[$index], '/');
                } elseif (!empty($prev[$placement])) {
                    $entry[$placement] = (string) $prev[$placement];
                }
            }

            $newMockups[$key] = $entry;
        }

        return $newMockups;
    }

    private function deleteColorMockupFiles(?array $colorMockups): void
    {
        if (!is_array($colorMockups)) {
            return;
        }

        foreach ($colorMockups as $data) {
            if (!is_array($data)) {
                continue;
            }

            foreach ($this->colorMockupPlacements() as $placement) {
                $this->deleteColorMockupPath($data[$placement] ?? null);
            }
        }
    }

    /**
     * Generate product variant SKU.
     */
    private function generateProductVariantSku(Product $product, string $color, string $size): string
    {
        $brandNames = collect(config('dtfta.brand_names', []));

        $brandCode = $brandNames->first(function ($item) use ($product) {
            return strtolower((string) ($item['name'] ?? '')) === strtolower((string) $product->brand);
        });

        $titlePart = strtoupper($product->category);
        $brandPart = strtoupper($brandCode['code'] ?? Str::slug((string) $product->brand, '_'));
        $modelPart = strtoupper($product->model_code);
        $colorPart = strtoupper($this->resolveColorKey($color));
        $sizePart = strtoupper($size);

        $baseSku = collect([
            'DTFTA-APP',
            $titlePart ?: 'PROD',
            $brandPart ?: 'GEN',
            $modelPart ?: 'NA',
            $colorPart ?: 'CLR',
            $sizePart ?: 'SIZE',
        ])->implode('-');

        $sku = $baseSku;
        $counter = 1;

        while (
            ProductVariant::where('sku', $sku)->exists()
        ) {
            $sku = $baseSku . '-' . $counter;
            $counter++;
        }

        return $sku;
    }                   

    /**
     * Delete product from CRM page.
     */
    public function destroyProduct(string $productId): RedirectResponse
    {
        $product = Product::with(['variants', 'printAreas'])->findOrFail($productId);
    
        $images = is_array($product->images) ? $product->images : [];
        foreach ($images as $imagePath) {
            Storage::disk('public')->delete((string) $imagePath);
        }

        $this->deleteColorMockupFiles(is_array($product->color_mockups) ? $product->color_mockups : null);
    
        $product->printAreas()->detach();
        $product->delete();
    
        AdminActivityLog::logActivity(
            auth()->id(),
            'Deleted Product',
            'Product',
            $product->id
        );
    
        return redirect()
            ->route('crm.products')
            ->with('success', 'Product deleted successfully.');
    }

    private function normalizeTags(?string $tags): ?array
    {
        if ($tags === null || trim($tags) === '') {
            return null;
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $tags)), fn($tag) => $tag !== ''));
        return empty($parts) ? null : $parts;
    }

    private function storeGalleryImages(Request $request): array
    {
        $paths = [];
        if (!$request->hasFile('gallery_images')) {
            return $paths;
        }

        foreach ((array) $request->file('gallery_images') as $file) {
            if ($file) {
                $paths[] = $file->store('products/gallery', 'public');
            }
        }

        return $paths;
    }

  

    /**
     * Show recorded Square charges and their billing breakdowns.
     */
    public function transactions(Request $request, SquareWalletService $squareWalletService): View
    {
        $data = $this->prepareViewData();
        $localSquareCharges = BillingCharge::query()
            ->where('meta->payment_provider', 'square')
            ->where('status', 'accepted')
            ->whereNotNull('order_id')
            ->whereNotNull('meta->square_payment_id')
            ->where('meta->square_payment_id', '<>', '');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));

        $chargeIdsByPaymentId = [];
        $oldestChargeAt = null;
        foreach ((clone $localSquareCharges)->get(['id', 'meta', 'created_at']) as $charge) {
            $paymentId = trim((string) data_get($charge->meta, 'square_payment_id', ''));
            if ($paymentId === '') {
                continue;
            }

            $chargeIdsByPaymentId[$paymentId][] = (int) $charge->id;
            if ($charge->created_at && (!$oldestChargeAt || $charge->created_at->lt($oldestChargeAt))) {
                $oldestChargeAt = $charge->created_at;
            }
        }

        $squarePaymentsByChargeId = [];
        $squareError = null;
        if ($chargeIdsByPaymentId !== []) {
            $paymentIds = array_keys($chargeIdsByPaymentId);
            sort($paymentIds);
            $locationId = trim((string) config('services.square.location_id', ''));
            $environment = strtolower((string) config('services.square.environment', 'sandbox'));
            $cacheKey = 'crm.square.dtfta-payments.' . hash(
                'sha256',
                $locationId . '|' . $environment . '|' .
                    hash('sha256', (string) config('services.square.access_token', '')) . '|' .
                    implode('|', $paymentIds)
            );
            $beginTime = ($oldestChargeAt ?: now()->subYear())->copy()->subMinutes(5)->toRfc3339String();

            try {
                $squarePaymentsByChargeId = Cache::remember(
                    $cacheKey,
                    now()->addMinute(),
                    fn () => $squareWalletService->listCompletedPaymentsForCharges(
                        $chargeIdsByPaymentId,
                        $beginTime,
                        now()->addMinute()->toRfc3339String()
                    )
                );
            } catch (SquareException $exception) {
                Log::error('Unable to load DTFTA order payments from Square.', [
                    'message' => $exception->getMessage(),
                ]);
                $squareError = 'Unable to load transactions from Square. Check the Square access token, environment, location, and PAYMENTS_READ permission.';
            } catch (\RuntimeException $exception) {
                Log::error('Square transaction integration is not configured.', [
                    'message' => $exception->getMessage(),
                ]);
                $squareError = 'Square transaction access is not configured. Check the Square access token and location.';
            }
        }

        $squareCharges = BillingCharge::query()
            ->whereIn('id', array_keys($squarePaymentsByChargeId))
            ->where('meta->payment_provider', 'square')
            ->where('status', 'accepted');

        if ($search !== '') {
            $squareCharges->where(function ($query) use ($search) {
                $query->where('meta->square_payment_id', 'like', '%' . $search . '%')
                    ->orWhereHas('order', function ($orderQuery) use ($search) {
                        $orderQuery->where('order_number', 'like', '%' . $search . '%')
                            ->orWhere('shopify_order_id', 'like', '%' . $search . '%');
                    });

                if (ctype_digit($search)) {
                    $query->orWhere('id', (int) $search)
                        ->orWhere('order_id', (int) $search)
                        ->orWhereHas('order.jobs', function ($jobQuery) use ($search) {
                            $jobQuery->where('id', (int) $search);
                        });
                }
            });
        }

        $data['search'] = $search;
        $data['squareError'] = $squareError;
        $data['squareEnvironment'] = strtolower((string) config('services.square.environment', 'sandbox'));
        $data['hasLinkedOrderCharges'] = $chargeIdsByPaymentId !== [];
        $data['squarePaymentsByChargeId'] = $squarePaymentsByChargeId;
        $data['squareTransactions'] = (clone $squareCharges)
            ->with(['shop', 'order.jobs'])
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('crm.transactions', $data);
    }

    /**
     * Show reports & analytics page.
     */
    public function reports(Request $request): View
    {
        $data = $this->prepareViewData();
        $data['reportsConfig'] = $this->getFeatures()['reports'] ?? [];
        $reportsData = $this->buildReportsData($request);
        $data = array_merge($data, $reportsData);
        return view('crm.reports', $data);
    }
    /**
     * Export current report data as CSV.
     */
    public function exportReportsCsv(Request $request): StreamedResponse
    {
        $reportsData = $this->buildReportsData($request);
        $rows = $reportsData['ordersByStore']->items();
        $filters = $reportsData['filters'];

        $fileName = 'reports_' . $filters['from']->format('Ymd') . '_to_' . $filters['to']->format('Ymd') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Store Domain', 'Total Orders', 'Fulfilled', 'Pending', 'Exceptions', 'Revenue']);

            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row->shop_domain,
                    (int) $row->total_orders,
                    (int) $row->fulfilled_orders,
                    (int) $row->pending_orders,
                    (int) $row->exception_orders,
                    number_format((float) $row->revenue, 2, '.', ''),
                ]);
            }

            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Show settings page.
     */
    public function settings(): View
    {
        $data = $this->prepareViewData();
        $data['settingsConfig'] = $this->getFeatures()['settings'] ?? [];
        return view('crm.settings', $data);
    }

    /**
     * Show notifications page.
     */
    public function notifications(): View
    {
        $data = $this->prepareViewData();
        $data['notificationsConfig'] = $this->getFeatures()['notifications'] ?? [];
        return view('crm.notifications', $data);
    }


    /**
     * Show users management page.
     */
    public function users(): View
    {
        $data = $this->prepareViewData();
        return view('crm.users', $data);
    }

    /**
     * Show store detail page.
     */
    public function storedetails(Request $request, string $storeId): View
    {
        $data = $this->prepareViewData();
        $statusOptions = $this->getStoreStatusOptions();

        $store = Shop::with('partnerProfile')
            ->withCount([
                'orders as total_orders_count',
                'jobs as pending_jobs_count' => function ($jobQuery) {
                    $jobQuery->whereIn('status', ['pending', 'artwork_needed', 'in_production']);
                },
            ])
            ->findOrFail($storeId);

        $ordersQuery = Order::withCount(['orderItems', 'jobs'])
            ->where('shop_id', $store->id)
            ->orderBy('created_at', 'desc');

        $orderStatusFilter = trim((string) $request->query('order_status', ''));
        if ($orderStatusFilter !== '') {
            $ordersQuery->where('fulfillment_status', $orderStatusFilter);
        }

        $orders = $ordersQuery->paginate(10)->appends($request->query());

        $orderStatuses = Order::where('shop_id', $store->id)
            ->whereNotNull('fulfillment_status')
            ->distinct()
            ->pluck('fulfillment_status')
            ->filter()
            ->values();

        $storeOrdersBaseQuery = Order::where('shop_id', $store->id);
        $totalRevenue = (float) ((clone $storeOrdersBaseQuery)->sum('total_price') ?? 0);
        $revenueLast30Days = (float) ((clone $storeOrdersBaseQuery)
            ->whereBetween('orders.created_at', [Carbon::now()->subDays(29)->startOfDay(), Carbon::now()->endOfDay()])
            ->sum('total_price') ?? 0);
        $fulfilledOrders = (clone $storeOrdersBaseQuery)
            ->whereIn('fulfillment_status', ['fulfilled', 'shipped', 'delivered'])
            ->count();
        $avgOrderValue = ($store->total_orders_count ?? 0) > 0
            ? ($totalRevenue / (int) $store->total_orders_count)
            : 0;

        $data['store'] = $store;
        $data['partnerProfile'] = $store->partnerProfile;
        $data['orders'] = $orders;
        $data['orderStatusOptions'] = $orderStatuses;
        $data['orderStatusFilter'] = $orderStatusFilter;
        $data['storeStatusOptions'] = $statusOptions;
        $data['storeMetrics'] = [
            'total_revenue' => $totalRevenue,
            'revenue_last_30_days' => $revenueLast30Days,
            'fulfilled_orders' => $fulfilledOrders,
            'avg_order_value' => $avgOrderValue,
        ];

        return view('crm.store-detail', $data);
    }
    /**
     * Update store status (active, suspended, uninstalled)
     */
    public function updateStoreStatus(Request $request, string $storeId): RedirectResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:active,suspended,uninstalled',
        ]);

        $store = Shop::findOrFail($storeId);
        $store->status = $validated['status'];
        if ($validated['status'] === 'uninstalled' && empty($store->uninstalled_at)) {
            $store->uninstalled_at = now();
        }
        if ($validated['status'] !== 'uninstalled') {
            $store->uninstalled_at = null;
        }
        $store->save();

        AdminActivityLog::logActivity(
            auth()->id(),
            'Updated Store Status to ' . $validated['status'],
            'Shop',
            $store->id
        );

        return redirect()
            ->route('crm.store-detail', $store->id)
            ->with('success', 'Store status updated successfully.');
    }
    /**
     * Create or update partner profile for a store
     */
    public function upsertPartnerProfile(Request $request, string $storeId): RedirectResponse
    {
        $validated = $request->validate([
            'brand_name' => 'nullable|string|max:255',
            'support_email' => 'nullable|email|max:255',
            'support_phone' => 'nullable|string|max:40',
            'return_address_street' => 'nullable|string|max:255',
            'return_address_city' => 'nullable|string|max:100',
            'return_address_state' => 'nullable|string|max:100',
            'return_address_zip' => 'nullable|string|max:20',
            'return_address_country' => 'nullable|string|max:100',
        ]);

        $store = Shop::findOrFail($storeId);
        PartnerProfile::updateOrCreate(
            ['shop_id' => $store->id],
            $validated
        );

        AdminActivityLog::logActivity(
            auth()->id(),
            'Updated Partner Profile',
            'Shop',
            $store->id
        );

        return redirect()
            ->route('crm.store-detail', $store->id)
            ->with('success', 'Partner profile saved successfully.');
    }
    /**
     * Show order detail page.
     */
    public function orderdetails(string $orderId): View
    {
        $data = $this->prepareViewData();
        $order = Order::with('shop', 'orderItems', 'shipments')->findOrFail($orderId);
        $data['order'] = $order;
        $latestBillingCharge = BillingCharge::query()
            ->where('order_id', $order->id)
            ->where('charge_type', 'pre_fulfillment')
            ->latest('id')
            ->first();
        $billingChargeStatus = strtolower((string) ($latestBillingCharge->status ?? ''));
        $data['billingChargeStatus'] = $billingChargeStatus !== '' ? $billingChargeStatus : null;
        $data['showRetryBilling'] = in_array($billingChargeStatus, ['pending', 'failed'], true);

        $extractTemplateId = function (OrderItem $item): ?string {
            $properties = is_array($item->properties) ? $item->properties : [];
            $payload = is_array($item->payload) ? $item->payload : [];

            $candidates = [
                $properties['_dtfta_template_id'] ?? null,
                $properties['dtfta_template_id'] ?? null,
                $properties['templateId'] ?? null,
                data_get($payload, 'properties._dtfta_template_id'),
                data_get($payload, 'properties.dtfta_template_id'),
                data_get($payload, 'templateId'),
            ];

            foreach ($candidates as $candidate) {
                $value = trim((string) $candidate);
                if ($value !== '') {
                    return $value;
                }
            }

            return null;
        };

        $templateIds = $order->orderItems
            ->map(fn (OrderItem $item) => $extractTemplateId($item))
            ->filter()
            ->unique()
            ->values();

        $customProducts = CustomProduct::with([
            'variants.artworks',
            'artworks',
        ])
            ->where(function ($query) use ($templateIds) {
                $query->whereIn('id', $templateIds->all())
                    ->orWhereIn('product_key', $templateIds->all());
            })
            ->get();

        $customProductsById = $customProducts->keyBy(fn ($cp) => (string) $cp->id);
        $customProductsByKey = $customProducts->keyBy(fn ($cp) => (string) $cp->product_key);
        $libraryArtworkIds = $customProducts
            ->flatMap(function ($customProduct) {
                $customArtworks = collect($customProduct->artworks ?? [])
                    ->merge(collect($customProduct->variants ?? [])->flatMap(fn ($variant) => $variant->artworks ?? []));

                return $customArtworks->map(function ($artwork) {
                    $meta = is_array($artwork->meta ?? null) ? $artwork->meta : [];
                    return trim((string) (
                        $meta['legacy_artwork_id']
                        ?? $meta['library_artwork_id']
                        ?? ''
                    ));
                });
            })
            ->filter(fn ($id) => $id !== '' && ctype_digit($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $libraryArtworkUrlById = Artwork::query()
            ->when($order->shop_id, fn ($query) => $query->where('shop_id', $order->shop_id))
            ->whereIn('id', $libraryArtworkIds->all())
            ->get(['id', 'url'])
            ->mapWithKeys(fn ($artwork) => [(string) $artwork->id => (string) $artwork->url])
            ->all();

        $data['orderItemCustomDetails'] = $order->orderItems->mapWithKeys(function (OrderItem $item) use ($extractTemplateId, $customProductsById, $customProductsByKey, $libraryArtworkUrlById, $order) {
            $properties = is_array($item->properties) ? $item->properties : [];
            $templateId = $extractTemplateId($item);
            $customProduct = $templateId ? ($customProductsById->get($templateId) ?? $customProductsByKey->get($templateId)) : null;

            $variantIdCandidate = trim((string) ($properties['_dtfta_variant_id'] ?? $properties['dtfta_variant_id'] ?? $properties['custom_product_variant_id'] ?? ''));
            $customVariant = null;

            if ($customProduct) {
                $variants = $customProduct->variants ?? collect();

                if ($variantIdCandidate !== '') {
                    $customVariant = $variants->first(function ($variant) use ($variantIdCandidate) {
                        return (string) $variant->id === $variantIdCandidate
                            || (string) $variant->shopify_variant_id === $variantIdCandidate
                            || (string) $variant->product_variant_id === $variantIdCandidate;
                    });
                }

                if (!$customVariant && $item->sku) {
                    $customVariant = $variants->first(fn ($variant) => strcasecmp((string) $variant->sku, (string) $item->sku) === 0);
                }
            }

            $artworks = $customVariant?->artworks
                ?? $customProduct?->artworks
                ?? collect();

            return [
                $item->id => [
                    'template_id' => $templateId,
                    'custom_product_id' => $customProduct?->id,
                    'product_variant_id' => $customVariant?->product_variant_id,
                    'custom_product_variant_id' => $customVariant?->id,
                    'layer_artworks' => $this->buildCrmOrderItemLayerArtworkRows(
                        $artworks,
                        (int) ($order->shop_id ?? 0),
                        $libraryArtworkUrlById
                    ),
                    'library_artworks' => $artworks
                        ->map(function ($artwork) use ($libraryArtworkUrlById) {
                            $meta = is_array($artwork->meta ?? null) ? $artwork->meta : [];
                            $libraryArtworkId = trim((string) (
                                $meta['legacy_artwork_id']
                                ?? $meta['library_artwork_id']
                                ?? ''
                            ));
                            if ($libraryArtworkId === '') {
                                return null;
                            }

                            $libraryArtworkUrl = trim((string) ($libraryArtworkUrlById[$libraryArtworkId] ?? ''));
                            if ($libraryArtworkUrl === '') {
                                return null;
                            }

                            $layersMeta = $meta['layers_meta'] ?? null;
                            $layersMeta = is_array($layersMeta) && $layersMeta !== [] ? array_values($layersMeta) : null;

                            return [
                                'placement' => strtolower(trim((string) ($artwork->placement ?? ''))),
                                'id' => $libraryArtworkId,
                                'url' => $libraryArtworkUrl,
                                'layers_meta' => $layersMeta,
                            ];
                        })
                        ->filter()
                        ->unique(fn ($item) => ($item['placement'] ?? '') . '|' . ($item['id'] ?? '') . '|' . ($item['url'] ?? ''))
                        ->values()
                        ->all(),
                    'custom_artworks' => $artworks
                        ->map(function ($artwork) {
                            $meta = is_array($artwork->meta ?? null) ? $artwork->meta : [];
                            $libraryArtworkId = trim((string) (
                                $meta['legacy_artwork_id']
                                ?? $meta['library_artwork_id']
                                ?? ''
                            ));
                            if ($libraryArtworkId !== '') {
                                return null;
                            }

                            $customArtworkUrl = trim((string) (
                                $meta['custom_artwork_url']
                                ?? $meta['custom_artwork_source']
                                ?? ''
                            ));
                            if ($customArtworkUrl === '') {
                                return null;
                            }

                            $layersMeta = $meta['layers_meta'] ?? null;
                            $layersMeta = is_array($layersMeta) && $layersMeta !== [] ? array_values($layersMeta) : null;

                            return [
                                'placement' => strtolower(trim((string) ($artwork->placement ?? ''))),
                                'url' => $customArtworkUrl,
                                'layers_meta' => $layersMeta,
                            ];
                        })
                        ->filter()
                        ->unique(fn ($item) => ($item['placement'] ?? '') . '|' . ($item['url'] ?? ''))
                        ->values()
                        ->all(),
                ],
            ];
        })->all();

        $data['jobs'] = Job::where('order_id', $orderId)
            ->with('shop')
            ->get();

        $jobIdsForOrder = $data['jobs']->pluck('id')->filter()->values()->all();
        $shipmentIdsForOrder = Shipment::where('order_id', $orderId)->pluck('id')->all();

        $data['activityLog'] = AdminActivityLog::query()
            ->where(function ($query) use ($orderId, $jobIdsForOrder, $shipmentIdsForOrder) {
                $query->where(function ($orderQuery) use ($orderId) {
                    $orderQuery->where('model_type', 'Order')
                        ->where('model_id', $orderId);
                });

                if (!empty($jobIdsForOrder)) {
                    $query->orWhere(function ($jobQuery) use ($jobIdsForOrder) {
                        $jobQuery->where('model_type', 'Job')
                            ->whereIn('model_id', $jobIdsForOrder);
                    });
                }

                if (!empty($shipmentIdsForOrder)) {
                    $query->orWhere(function ($shipmentQuery) use ($shipmentIdsForOrder) {
                        $shipmentQuery->where('model_type', 'Shipment')
                            ->whereIn('model_id', $shipmentIdsForOrder);
                    });
                }
            })
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->paginate(10, ['*'], 'activity_page')
            ->appends(request()->query());

        return view('crm.order-detail', $data);
    }

    /**
     * API: Retry billing for an order
     */
    public function retryBilling(Request $request, BillingService $billingService): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['required', 'integer', Rule::exists('orders', 'id')],
        ]);

        $order = Order::with('shop')->findOrFail((int) $validated['order_id']);
        $shop = $order->shop;

        if (!$shop) {
            return response()->json([
                'success' => false,
                'message' => 'Shop not found for this order.',
            ], 422);
        }

        $latestCharge = BillingCharge::query()
            ->where('order_id', $order->id)
            ->where('charge_type', 'pre_fulfillment')
            ->latest('id')
            ->first();

        if ($latestCharge && $latestCharge->status === 'accepted') {
            return response()->json([
                'success' => true,
                'message' => 'Billing is already paid for this order.',
                'data' => [
                    'billing_status' => 'accepted',
                    'show_retry_button' => false,
                ],
            ]);
        }

        $result = $billingService->chargePreFulfillment($shop, $order);
        $latestStatus = strtolower((string) data_get($result, 'data.billing_charge.status', ''));
        $isAccepted = ($result['success'] ?? false) === true || $latestStatus === 'accepted';

        return response()->json([
            'success' => $isAccepted,
            'message' => $result['message'] ?? ($isAccepted ? 'Billing retry succeeded.' : 'Billing retry failed.'),
            'data' => [
                'billing_status' => $latestStatus !== '' ? $latestStatus : ($isAccepted ? 'accepted' : 'failed'),
                'show_retry_button' => !$isAccepted,
            ],
            'errors' => $result['errors'] ?? [],
        ], $isAccepted ? 200 : (($result['status'] ?? 422)));
    }

    /**
     * API: Update status for job or order
     */
    public function updateStatus(
        Request $request,
        BillingService $billingService,
        ShopifyService $shopifyService
    )
    {
        $id = $request->input('id');
        $type = $request->input('type');
        $status = $request->input('status');
    
        $allowedStatuses = [
            'pending',
            'artwork_needed',
            'in_production',
            'shipped',
            'cancelled',
            'failed',
            'exception',
        ];
    
        if (!in_array($status, $allowedStatuses, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid status.',
            ], 422);
        }
    
        try {
            if ($type === 'job') {
                $job = Job::findOrFail($id);
                $order = $job->order;
                $fulfillmentCreatedWithoutTracking = false;

                if (
                    $status === 'shipped'
                    && $order
                    && !empty($order->shopify_order_id)
                    && !$order->hasShopifyFulfillment()
                ) {
                    $fulfillmentResult = $this->createShopifyFulfillmentForOrder(
                        $order,
                        $job,
                        $billingService,
                        $shopifyService
                    );

                    if (!($fulfillmentResult['success'] ?? false)) {
                        return response()->json([
                            'success' => false,
                            'code' => 'SHOPIFY_FULFILLMENT_CREATE_FAILED',
                            'message' => $fulfillmentResult['message'] ?? 'Shopify fulfillment could not be created.',
                            'errors' => $fulfillmentResult['errors'] ?? [],
                        ], $fulfillmentResult['status'] ?? 422);
                    }

                    $fulfillmentCreatedWithoutTracking = true;
                }

                DB::transaction(function () use ($job, $status) {
                    $job->update(['status' => $status]);

                    if ($job->order) {
                        $job->order->update([
                            'status' => $status,
                            'fulfillment_status' => $status,
                        ]);
                    }
                });
    
                AdminActivityLog::logActivity(
                    auth()->id(),
                    'Updated Job Status to ' . $status,
                    'Job',
                    $job->id
                );
    
                return response()->json([
                    'success' => true,
                    'message' => $fulfillmentCreatedWithoutTracking
                        ? 'Shopify fulfillment created without tracking. Add tracking from the Shipping page.'
                        : 'Job status updated successfully',
                    'status' => $status,
                    'job_id' => $job->id,
                    'fulfillment_created_without_tracking' => $fulfillmentCreatedWithoutTracking,
                ]);
            }
    
            if ($type === 'order') {
                $order = Order::findOrFail($id);
                $fulfillmentCreatedWithoutTracking = false;

                if (
                    $status === 'shipped'
                    && !empty($order->shopify_order_id)
                    && !$order->hasShopifyFulfillment()
                ) {
                    $fulfillmentResult = $this->createShopifyFulfillmentForOrder(
                        $order,
                        $order->jobs()->first(),
                        $billingService,
                        $shopifyService
                    );

                    if (!($fulfillmentResult['success'] ?? false)) {
                        return response()->json([
                            'success' => false,
                            'code' => 'SHOPIFY_FULFILLMENT_CREATE_FAILED',
                            'message' => $fulfillmentResult['message'] ?? 'Shopify fulfillment could not be created.',
                            'errors' => $fulfillmentResult['errors'] ?? [],
                        ], $fulfillmentResult['status'] ?? 422);
                    }

                    $fulfillmentCreatedWithoutTracking = true;
                }

                $order->update([
                    'status' => $status,
                    'fulfillment_status' => $status,
                ]);
    
                AdminActivityLog::logActivity(
                    auth()->id(),
                    'Updated Order Status to ' . $status,
                    'Order',
                    $order->id
                );
    
                return response()->json([
                    'success' => true,
                    'message' => $fulfillmentCreatedWithoutTracking
                        ? 'Shopify fulfillment created without tracking. Add tracking from the Shipping page.'
                        : 'Order status updated successfully',
                    'status' => $status,
                    'order_id' => $order->id,
                    'fulfillment_created_without_tracking' => $fulfillmentCreatedWithoutTracking,
                ]);
            }
    
            return response()->json([
                'success' => false,
                'message' => 'Invalid type.',
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    private function createShopifyFulfillmentForOrder(
        Order $order,
        ?Job $job,
        BillingService $billingService,
        ShopifyService $shopifyService
    ): array {
        $job = $job ?: $order->jobs()->first();
        if (!$job) {
            return [
                'success' => false,
                'status' => 422,
                'message' => 'A CRM job is required before creating a shipment.',
                'errors' => [],
            ];
        }

        $shop = Shop::find($order->shop_id);
        if (!$shop) {
            return [
                'success' => false,
                'status' => 404,
                'message' => 'Shop not found for this order.',
                'errors' => [],
            ];
        }

        $fulfillableItemsResult = $shopifyService->getFulfillableLineItemsForOrder(
            (int) $shop->id,
            $order->shopify_order_id
        );
        if (!($fulfillableItemsResult['success'] ?? false)) {
            return [
                'success' => false,
                'status' => $fulfillableItemsResult['status'] ?? 502,
                'message' => $fulfillableItemsResult['message'] ?? 'Unable to retrieve fulfillable items from Shopify.',
                'errors' => $fulfillableItemsResult['errors'] ?? [],
            ];
        }

        $billingResult = $billingService->ensurePreFulfillmentPaid($shop, $order);
        if (!($billingResult['success'] ?? false)) {
            return [
                'success' => false,
                'status' => $billingResult['status'] ?? 402,
                'message' => $billingResult['message'] ?? 'Pre-fulfillment billing is not paid.',
                'errors' => $billingResult['errors'] ?? [],
            ];
        }

        $shipment = Shipment::query()
            ->where('order_id', $order->id)
            ->where('shop_id', $shop->id)
            ->whereNull('shipment_id')
            ->where('status', 'exception')
            ->latest('id')
            ->first() ?: new Shipment();

        $shipment->fill([
            'job_id' => $job->id,
            'order_id' => $order->id,
            'shop_id' => $shop->id,
            'carrier' => 'manual',
            'tracking_number' => '',
            'status' => 'processing',
            'shipped_at' => now(),
            'payload' => [
                'source' => 'crm_status_update',
                'billing' => $billingResult,
                'line_items_by_fulfillment_order' => $fulfillableItemsResult['data'],
            ],
        ]);
        $shipment->save();

        $fulfillmentResult = $shopifyService->createFulfillment(
            (int) $shop->id,
            $order->shopify_order_id,
            [
                'line_items_by_fulfillment_order' => $fulfillableItemsResult['data'],
                'tracking_info' => [],
                'notify_customer' => false,
            ]
        );

        $fulfillmentGid = (string) data_get($fulfillmentResult, 'data.id', '');
        if (!($fulfillmentResult['success'] ?? false) || $fulfillmentGid === '') {
            $message = $fulfillmentResult['message']
                ?? 'Shopify did not return a fulfillment ID.';
            $shipment->update([
                'status' => 'exception',
                'payload' => array_merge((array) $shipment->payload, [
                    'shopify_fulfillment_error' => $fulfillmentResult,
                ]),
            ]);

            return [
                'success' => false,
                'status' => $fulfillmentResult['status'] ?? 502,
                'message' => $message,
                'errors' => $fulfillmentResult['errors'] ?? [],
            ];
        }

        $shipment->update([
            'shipment_id' => Str::afterLast($fulfillmentGid, '/'),
            'status' => 'created',
            'created_at_shopify' => now(),
            'updated_at_shopify' => now(),
            'payload' => array_merge((array) $shipment->payload, [
                'shopify_fulfillment' => $fulfillmentResult['data'],
            ]),
        ]);

        AdminActivityLog::logActivity(
            auth()->id(),
            'Shopify fulfillment created from shipped status',
            'Shipment',
            $shipment->id,
            ['order_id' => $order->id]
        );

        return [
            'success' => true,
            'shipment' => $shipment,
        ];
    }

    /**
     * API: Get activity log for a job or order
     */
    public function getActivityLog(Request $request)
    {
        $id = $request->input('id');
        $type = $request->input('type');
        $perPage = max(1, min((int) $request->input('per_page', 10), 50));
        $page = max(1, (int) $request->input('page', 1));

        try {
            if ($type === 'job') {
                $activities = AdminActivityLog::query()
                    ->where('model_type', 'Job')
                    ->where('model_id', $id);
            } else {
                $jobIds = Job::where('order_id', $id)->pluck('id')->all();
                $shipmentIds = Shipment::where('order_id', $id)->pluck('id')->all();
                $activities = AdminActivityLog::query()
                    ->where(function ($query) use ($id, $jobIds, $shipmentIds) {
                        $query->where(function ($orderQuery) use ($id) {
                            $orderQuery->where('model_type', 'Order')
                                ->where('model_id', $id);
                        });

                    if (!empty($jobIds)) {
                            $query->orWhere(function ($jobQuery) use ($jobIds) {
                                $jobQuery->where('model_type', 'Job')
                                    ->whereIn('model_id', $jobIds);
                            });
                        }

                        if (!empty($shipmentIds)) {
                            $query->orWhere(function ($shipmentQuery) use ($shipmentIds) {
                                $shipmentQuery->where('model_type', 'Shipment')
                                    ->whereIn('model_id', $shipmentIds);
                            });
                        }
                    });
            }

            $paginated = $activities
                ->orderBy('created_at', 'desc')
                ->with('user')
                ->paginate($perPage, ['*'], 'page', $page);

            $result = collect($paginated->items())->map(function ($activity) {
                return [
                    'id' => $activity->id,
                    'action' => $activity->action,
                    'model_type' => $activity->model_type,
                    'created_at' => $activity->created_at,
                    'user' => $activity->user ? ['id' => $activity->user->id, 'name' => $activity->user->name] : null,
                ];
            });

            return response()->json([
                'success' => true,
                'activities' => $result,
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * API: Return current order status
     */
    public function getOrderStatus($orderId)
    {
        try {
            $order = Order::findOrFail($orderId);
            return response()->json(['success' => true, 'status' => $order->fulfillment_status]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }
    /**
     * API: Get real-time notifications for the logged-in user
     */
    public function getRealtimeNotifications(): JsonResponse
    {
        if (!$this->resolveApiUser()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $payload = $this->buildHeaderNotifications();
        return response()->json([
            'success' => true,
            'count' => count($payload['notifications']),
            'unread_count' => $payload['unread_count'],
            'notifications' => $payload['notifications'],
            'timestamp' => now()->toDateTimeString(),
        ]);
    }
    /**
     * API: Get paginated notifications with filtering options
     */
    public function getNotifications(Request $request): JsonResponse
    {
        $user = $this->resolveApiUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $type = strtolower((string) $request->query('type', ''));
        $readFilter = strtolower((string) $request->query('read', 'all'));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(50, max(1, (int) $request->query('per_page', 15)));
        $poolSize = max(120, $page * $perPage * 3);
        $readAt = $user->notification_last_read_at;

        $items = $this->buildNotificationPool($poolSize)
            ->map(function ($item) use ($readAt) {
                $createdAt = $item['created_at'];
                $item['is_read'] = $readAt ? $createdAt->lte($readAt) : false;
                $item['time_ago'] = $createdAt ? $createdAt->diffForHumans() : '';
                $item['created_at'] = optional($createdAt)->toDateTimeString();
                return $item;
            });

        if (in_array($type, ['order', 'job', 'shipment'], true)) {
            $items = $items->where('entity_type', $type);
        }

        if ($readFilter === 'unread') {
            $items = $items->where('is_read', false);
        } elseif ($readFilter === 'read') {
            $items = $items->where('is_read', true);
        }

        $items = $items->values();
        $total = $items->count();
        $pagedItems = $items->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'success' => true,
            'data' => $pagedItems,
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => (int) ceil($total / $perPage),
            ],
            'unread_count' => $this->computeUnreadCount($readAt),
        ]);
    }
    /**
     * API: Mark notifications as read based on provided IDs or mark all as read
     */
    public function markNotificationsRead(Request $request): JsonResponse
    {
        $user = $this->resolveApiUser();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $notificationIds = $request->input('notification_ids', []);
        if (!is_array($notificationIds) || empty($notificationIds)) {
            $user->notification_last_read_at = now();
            $user->save();
            return response()->json(['success' => true, 'unread_count' => 0]);
        }

        $latestTimestamp = null;
        foreach ($notificationIds as $notificationId) {
            if (!is_string($notificationId) || !str_contains($notificationId, '_')) {
                continue;
            }
            [$type, $entityId] = explode('_', $notificationId, 2);
            if (!is_numeric($entityId)) {
                continue;
            }

            $createdAt = null;
            if ($type === 'order') {
                $createdAt = Order::whereKey((int) $entityId)->value('created_at');
            } elseif ($type === 'job') {
                $createdAt = Job::whereKey((int) $entityId)->value('created_at');
            } elseif ($type === 'shipment') {
                $createdAt = Shipment::whereKey((int) $entityId)->value('created_at');
            }

            if ($createdAt && (!$latestTimestamp || $createdAt > $latestTimestamp)) {
                $latestTimestamp = $createdAt;
            }
        }

        if ($latestTimestamp) {
            $current = $user->notification_last_read_at;
            $user->notification_last_read_at = $current && $current > $latestTimestamp
                ? $current
                : $latestTimestamp;
            $user->save();
        }

        return response()->json([
            'success' => true,
            'unread_count' => $this->computeUnreadCount($user->notification_last_read_at),
        ]);
    }

    /**
     * CRM order detail: one row per layer meta entry that references a shop Artwork id, with URL resolved from artworks.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\CustomProductArtwork>  $artworks
     * @return array<int, array{placement: string, artwork_id: string, artwork_url: ?string, layer: array<string, mixed>}>
     */
    private function buildCrmOrderItemLayerArtworkRows(iterable $artworks, int $shopId, array $prefetchedUrlById): array
    {
        $artworks = collect($artworks);
        $urlById = [];
        foreach ($prefetchedUrlById as $key => $value) {
            $urlById[(string) $key] = trim((string) $value);
        }

        $neededIds = [];
        foreach ($artworks as $artwork) {
            $meta = is_array($artwork->meta ?? null) ? $artwork->meta : [];
            foreach ((array) ($meta['layers_meta'] ?? []) as $layer) {
                if (! is_array($layer)) {
                    continue;
                }
                $aid = trim((string) (
                    $layer['library_artwork_id'] ?? $layer['artwork_id']
                    ?? $layer['libraryArtworkId'] ?? $layer['artworkId'] ?? ''
                ));
                if ($aid !== '' && ctype_digit($aid)) {
                    $neededIds[$aid] = true;
                }
            }
        }

        $missingIds = [];
        foreach (array_keys($neededIds) as $id) {
            if (($urlById[$id] ?? '') === '') {
                $missingIds[] = (int) $id;
            }
        }

        if ($missingIds !== [] && $shopId > 0) {
            $fetched = Artwork::query()
                ->where('shop_id', $shopId)
                ->whereIn('id', $missingIds)
                ->get(['id', 'url']);
            foreach ($fetched as $row) {
                $urlById[(string) $row->id] = trim((string) ($row->url ?? ''));
            }
        }

        $out = [];
        foreach ($artworks as $artwork) {
            $meta = is_array($artwork->meta ?? null) ? $artwork->meta : [];
            $layers = $meta['layers_meta'] ?? null;
            if (! is_array($layers) || $layers === []) {
                continue;
            }
            $placement = strtolower(trim((string) ($artwork->placement ?? '')));
            foreach ($layers as $layer) {
                if (! is_array($layer)) {
                    continue;
                }
                $aid = trim((string) (
                    $layer['library_artwork_id'] ?? $layer['artwork_id']
                    ?? $layer['libraryArtworkId'] ?? $layer['artworkId'] ?? ''
                ));
                if ($aid === '' || ! ctype_digit($aid)) {
                    continue;
                }
                $url = $urlById[$aid] ?? null;
                $url = ($url !== null && $url !== '') ? $url : null;
                $out[] = [
                    'placement' => $placement,
                    'artwork_id' => $aid,
                    'artwork_url' => $url,
                    'layer' => $layer,
                ];
            }
        }

        return $out;
    }
}
