@extends('layouts.app')

@section('title', 'DTFTA CRM - Order Detail')
@section('page-title', 'Order Details')
@section('content')

    <div class="ld-page">
        <!-- RIGHT PANEL -->
        <div class="ld-header-panel">
            <div class="ld-right-header">
                @if (isset($order))
                    @php
                        $orderPayload = is_array($order->payload ?? null)
                            ? $order->payload
                            : (is_array($order->raw_data ?? null) ? $order->raw_data : []);

                        $shippingAddress = data_get($orderPayload, 'shipping_address', []);
                        $billingAddress = data_get($orderPayload, 'billing_address', []);
                        $resolvedAddress = is_array($shippingAddress) && !empty($shippingAddress) ? $shippingAddress : $billingAddress;

                        $addressParts = array_values(array_filter([
                            data_get($resolvedAddress, 'address1'),
                            data_get($resolvedAddress, 'address2'),
                            data_get($resolvedAddress, 'city'),
                            data_get($resolvedAddress, 'province'),
                            data_get($resolvedAddress, 'zip'),
                            data_get($resolvedAddress, 'country'),
                        ], fn ($value) => filled($value)));
                    @endphp
                    <div class="job-info-card ld-card ld-right-header-block">
                        <div class="job-info-row">
                            <span>Order ID</span>
                            <b>#{{ $order->id ?? 'N/A' }}</b>
                        </div>
                        <div class="job-info-row">
                            <span>Shopify Order ID</span>
                            <b>{{ $order->shopify_order_id ?? 'N/A' }}</b>
                        </div>
                        <div class="job-info-row">
                            <span>Order Number</span>
                            <b>{{ $order->order_number ?? data_get($orderPayload, 'order_number', 'N/A') }}</b>
                        </div>
                        <div class="job-info-row">
                            <span>Store Name</span>
                            <b>{{ $order->shop->shop_domain ?? 'N/A' }}</b>
                        </div>
                        <div class="job-info-row">
                            <span>Customer</span>
                            <b>{{ $order->customer_name ?? 'N/A' }}</b>
                        </div>
                        <div class="job-info-row">
                            <span>Customer Email</span>
                            <b>{{ $order->customer_email ?? 'N/A' }}</b>
                        </div>
                        <div class="job-info-row">
                            <span>Customer Address</span>
                            <b style="text-align: right; max-width: 70%; word-break: break-word;">
                                {{ !empty($addressParts) ? implode(', ', $addressParts) : 'N/A' }}
                            </b>
                        </div>
                        @php
                            $currentStatusValue = strtolower((string) ($order->fulfillment_status ?? ''));
                            $currentStatusIsBillingPending = str_contains($currentStatusValue, 'billing')
                                || in_array($currentStatusValue, ['payment_pending', 'payment_required'], true);
                        @endphp
                        <div class="job-info-row status-row">
                            <span>Current Status</span>
                            <span id="statusBadge"
                                class="status-badge {{ $currentStatusIsBillingPending ? 'status-billing-pending' : '' }}">{{ strtoupper(str_replace('_', ' ', $order->fulfillment_status)) }}</span>
                        </div>
                    </div>
                @endif
                <div class="ld-section ld-right-header-block">
                    <div class="ld-card">
                        <h3>Print Details</h3>
                        <div class="ld-info">
                            <div><span>Status</span><b>{{ $order->fulfillment_status ?? 'pending' }}</b></div>
                            <div><span>Created
                                    At</span><b>{{ $order->created_at_shopify?->format('Y-m-d H:i') ?? 'N/A' }}</b>
                            </div>
                            <div><span>Updated
                                    At</span><b>{{ $order->updated_at_shopify?->format('Y-m-d H:i') ?? 'N/A' }}</b>
                            </div>
                        </div>

                        @php
                            $orderItems = collect($order->orderItems ?? []);
                        @endphp
                        <div style="margin-top: 14px;">
                            <h4 style="margin: 0 0 10px; font-size: 14px;">Imprint Line Items</h4>

                            @if ($orderItems->isEmpty())
                                <p style="margin: 0; color: #94a3b8;">No line item imprint details found.</p>
                            @else
                                <div style="display: grid; gap: 10px;">
                                    @foreach ($orderItems as $item)
                                        @php
                                            $props = is_array($item->properties) ? $item->properties : [];
                                            $payload = is_array($item->payload) ? $item->payload : [];
                                            $customDetail = $orderItemCustomDetails[$item->id] ?? null;

                                            $dtftaType = $props['_dtfta_type'] ?? $item->dtfta_type ?? 'N/A';
                                            $color = $props['_dtfta_garment_color']
                                                ?? data_get($payload, 'variant_title')
                                                ?? $item->variant_title
                                                ?? 'N/A';
                                            $size = $props['_dtfta_garment_size'] ?? 'N/A';
                                            $printPlan = $props['_dtfta_print_plan'] ?? 'N/A';
                                            $adminProductId = $props['_dtfta_admin_product_id'] ?? null;
                                            $originalProductName = $props['_dtfta_original_product_name'] ?? null;

                                            $layerArtworks = is_array($customDetail['layer_artworks'] ?? null) ? $customDetail['layer_artworks'] : [];
                                            $useLayerArtworks = $layerArtworks !== [];

                                            $artworkEntries = [];
                                            if (! $useLayerArtworks) {
                                                foreach ($props as $key => $value) {
                                                    if (str_starts_with((string) $key, '_dtfta_artwork_') && filled($value)) {
                                                        $cleanLabel = str_replace(['_dtfta_artwork_', '_url', '_'], ['', '', ' '], (string) $key);
                                                        $artworkEntries[] = [
                                                            'label' => strtoupper(trim($cleanLabel)),
                                                            'url' => (string) $value,
                                                            'layers_meta' => null,
                                                        ];
                                                    }
                                                }

                                                if (empty($artworkEntries)) {
                                                    $payloadImage = data_get($payload, 'image.src');
                                                    if (filled($payloadImage)) {
                                                        $artworkEntries[] = ['label' => 'IMAGE', 'url' => (string) $payloadImage, 'layers_meta' => null];
                                                    }
                                                }

                                                if (!empty($customDetail['library_artworks'] ?? [])) {
                                                    foreach ($customDetail['library_artworks'] as $libraryArtwork) {
                                                        $placement = strtoupper(str_replace('_', ' ', trim((string) ($libraryArtwork['placement'] ?? ''))));
                                                        $lm = $libraryArtwork['layers_meta'] ?? null;
                                                        $lm = is_array($lm) && $lm !== [] ? $lm : null;
                                                        $artworkEntries[] = [
                                                            'label' => $placement !== '' ? ('ARTWORK ' . $placement) : ' ARTWORK',
                                                            'url' => (string) ($libraryArtwork['url'] ?? ''),
                                                            'layers_meta' => $lm,
                                                        ];
                                                    }
                                                }

                                                if (!empty($customDetail['custom_artworks'] ?? [])) {
                                                    foreach ($customDetail['custom_artworks'] as $index => $customArtwork) {
                                                        $placement = strtoupper(str_replace('_', ' ', trim((string) ($customArtwork['placement'] ?? ''))));
                                                        $lm = $customArtwork['layers_meta'] ?? null;
                                                        $lm = is_array($lm) && $lm !== [] ? $lm : null;
                                                        $artworkEntries[] = [
                                                            'label' => $placement !== '' ? ('CUSTOM ARTWORK ' . $placement) : ('CUSTOM ARTWORK ' . ($index + 1)),
                                                            'url' => (string) ($customArtwork['url'] ?? ''),
                                                            'layers_meta' => $lm,
                                                        ];
                                                    }
                                                }
                                            }
                                        @endphp
                                        <details {{ $loop->first ? 'open' : '' }} style="border: 1px solid rgba(148, 163, 184, 0.25); border-radius: 10px; background: linear-gradient(135deg, rgba(30,41,59,0.5), rgba(15,23,42,0.55)); overflow: hidden;">
                                            <summary style="display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 12px; cursor: pointer; list-style: none;">
                                                <strong>{{ $item->title ?? 'Line Item' }}</strong>
                                                <span style="color: #94a3b8;">Qty: {{ $item->quantity ?? 1 }}</span>
                                            </summary>
                                            <div style="display: grid; gap: 6px; font-size: 13px; padding: 0 12px 12px; border-top: 1px solid rgba(148, 163, 184, 0.15);">
                                                @if (filled($originalProductName))
                                                    <div><span style="color: #94a3b8;">Original Product:</span> <b>{{ $originalProductName }}</b></div>
                                                @endif
                                                @if (filled($adminProductId))
                                                    <div><span style="color: #94a3b8;">Product ID:</span> <b>{{ $adminProductId }}</b></div>
                                                @endif
                                                <div><span style="color: #94a3b8;">DTFA Type:</span> <b>{{ $dtftaType }}</b></div>
                                                <div><span style="color: #94a3b8;">Color:</span> <b>{{ $color }}</b></div>
                                                <div><span style="color: #94a3b8;">Size:</span> <b>{{ $size }}</b></div>
                                                <div><span style="color: #94a3b8;">Print Plan:</span> <b style="word-break: break-word;">{{ $printPlan }}</b></div>
                                                <div>
                                                    <span style="color: #94a3b8;">Artwork URL:</span>
                                                    @if ($useLayerArtworks)
                                                        <div style="display: grid; gap: 6px; margin-top: 6px;">
                                                            @foreach ($layerArtworks as $row)
                                                                @php
                                                                    $layer = is_array($row['layer'] ?? null) ? $row['layer'] : [];
                                                                    $placementLabel = strtoupper(str_replace('_', ' ', trim((string) ($row['placement'] ?? ''))));
                                                                    $layerTitle = trim((string) ($layer['label'] ?? $layer['layer_id'] ?? 'Layer'));
                                                                    $cardTitle = ($placementLabel !== '' ? $placementLabel . ' — ' : '') . ($layerTitle !== '' ? $layerTitle : 'Layer');
                                                                    $placementKey = preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) ($row['placement'] ?? ''))));
                                                                    $placementKey = trim((string) $placementKey, '_');
                                                                    $artworkPropertyKey = '_dtfta_artwork_' . $placementKey . '_url';
                                                                    $resolvedUrl = trim((string) ($props[$artworkPropertyKey] ?? $row['artwork_url'] ?? ''));
                                                                    $artworkId = trim((string) ($row['artwork_id'] ?? ''));
                                                                    $position = trim((string) ($layer['label'] ?? $layer['layer_id'] ?? ''));
                                                                    if ($position === '') {
                                                                        $position = '—';
                                                                    }
                                                                    $unit = trim((string) ($layer['unit'] ?? ''));
                                                                    $left = $layer['left'] ?? null;
                                                                    $top = $layer['top'] ?? null;
                                                                    $width = $layer['width'] ?? null;
                                                                    $height = $layer['height'] ?? null;
                                                                    $rotation = $layer['rotation'] ?? null;
                                                                    $fmt = function ($v) {
                                                                        if ($v === null || $v === '') {
                                                                            return '—';
                                                                        }
                                                                        if (! is_numeric($v)) {
                                                                            return (string) $v;
                                                                        }
                                                                        $s = rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');

                                                                        return $s === '' || $s === '-' ? '0' : $s;
                                                                    };
                                                                    $right = is_numeric($left) && is_numeric($width) ? ((float) $left + (float) $width) : null;
                                                                @endphp
                                                                <div style="padding: 8px 10px; border: 1px solid rgba(96,165,250,0.28); border-radius: 8px; background: rgba(15,23,42,0.55);">
                                                                    <div style="font-size: 11px; color: #93c5fd; letter-spacing: 0.04em; margin-bottom: 3px;">{{ $cardTitle }}</div>
                                                                    @if ($artworkId !== '')
                                                                        <div style="font-size: 10px; color: #64748b; margin-bottom: 4px;">Artwork ID: <b style="color:#94a3b8;">{{ $artworkId }}</b></div>
                                                                    @endif
                                                                    @if ($resolvedUrl !== '')
                                                                        <div style="display: flex; align-items: center; gap: 8px;">
                                                                            <a href="{{ $resolvedUrl }}" target="_blank" rel="noopener noreferrer" title="{{ $resolvedUrl }}" style="color: #60a5fa; text-decoration: none; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex: 1;">
                                                                                {{ \Illuminate\Support\Str::limit($resolvedUrl, 85) }}
                                                                            </a>
                                                                            <a href="{{ $resolvedUrl }}" target="_blank" rel="noopener noreferrer" style="color: #93c5fd; font-size: 11px; text-decoration: none; border: 1px solid rgba(147,197,253,0.35); border-radius: 999px; padding: 2px 8px;">
                                                                                Open
                                                                            </a>
                                                                        </div>
                                                                    @else
                                                                        <div style="font-size: 12px; color: #94a3b8;">URL not found for this artwork id.</div>
                                                                    @endif
                                                                    <div style="margin-top: 8px; padding-top: 8px; border-top: 1px solid rgba(148,163,184,0.2);">
                                                                        <div style="font-size: 10px; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 6px;">Layer meta</div>
                                                                        <div style="font-size: 11px; line-height: 1.45; padding: 6px 8px; border-radius: 6px; background: rgba(30,41,59,0.45); border: 1px solid rgba(148,163,184,0.12);">
                                                                            <div><span style="color:#94a3b8;">Position:</span> <b style="color:#e2e8f0;">{{ $position }}</b>@if (($layer['kind'] ?? '') !== '') <span style="color:#64748b;">({{ $layer['kind'] }})</span>@endif</div>
                                                                            <div style="display:flex; flex-wrap:wrap; gap:6px 12px; margin-top:4px;">
                                                                                <span><span style="color:#94a3b8;">Left:</span> <b style="color:#e2e8f0;">{{ $fmt($left) }}</b></span>
                                                                                <span><span style="color:#94a3b8;">Top:</span> <b style="color:#e2e8f0;">{{ $fmt($top) }}</b></span>
                                                                                <span><span style="color:#94a3b8;">Right:</span> <b style="color:#e2e8f0;">{{ $fmt($right) }}</b></span>
                                                                                <span><span style="color:#94a3b8;">Width:</span> <b style="color:#e2e8f0;">{{ $fmt($width) }}</b></span>
                                                                                <span><span style="color:#94a3b8;">Height:</span> <b style="color:#e2e8f0;">{{ $fmt($height) }}</b></span>
                                                                                <span><span style="color:#94a3b8;">Rotation:</span> <b style="color:#e2e8f0;">{{ is_numeric($rotation) ? $fmt($rotation) . '°' : $fmt($rotation) }}</b></span>
                                                                                <span><span style="color:#94a3b8;">Units:</span> <b style="color:#e2e8f0;">{{ $unit !== '' ? $unit : '—' }}</b></span>
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            @endforeach
                                                        </div>
                                                    @elseif (empty($artworkEntries))
                                                        <b>N/A</b>
                                                    @else
                                                        <div style="display: grid; gap: 6px; margin-top: 6px;">
                                                            @foreach ($artworkEntries as $artwork)
                                                                <div style="padding: 8px 10px; border: 1px solid rgba(96,165,250,0.28); border-radius: 8px; background: rgba(15,23,42,0.55);">
                                                                    <div style="font-size: 11px; color: #93c5fd; letter-spacing: 0.04em; margin-bottom: 3px;">{{ $artwork['label'] }}</div>
                                                                    <div style="display: flex; align-items: center; gap: 8px;">
                                                                        <a href="{{ $artwork['url'] }}" target="_blank" rel="noopener noreferrer" title="{{ $artwork['url'] }}" style="color: #60a5fa; text-decoration: none; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex: 1;">
                                                                            {{ \Illuminate\Support\Str::limit($artwork['url'], 85) }}
                                                                        </a>
                                                                        <a href="{{ $artwork['url'] }}" target="_blank" rel="noopener noreferrer" style="color: #93c5fd; font-size: 11px; text-decoration: none; border: 1px solid rgba(147,197,253,0.35); border-radius: 999px; padding: 2px 8px;">
                                                                            Open
                                                                        </a>
                                                                    </div>
                                                                    @php
                                                                        $layersMeta = $artwork['layers_meta'] ?? null;
                                                                    @endphp
                                                                    @if (is_array($layersMeta) && $layersMeta !== [])
                                                                        <div style="margin-top: 8px; padding-top: 8px; border-top: 1px solid rgba(148,163,184,0.2);">
                                                                            <div style="font-size: 10px; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 6px;">Layer meta</div>
                                                                            <div style="display: grid; gap: 6px;">
                                                                                @foreach ($layersMeta as $layer)
                                                                                    @php
                                                                                        $layer = is_array($layer) ? $layer : [];
                                                                                        $position = trim((string) ($layer['label'] ?? $layer['layer_id'] ?? ''));
                                                                                        if ($position === '') {
                                                                                            $position = '—';
                                                                                        }
                                                                                        $unit = trim((string) ($layer['unit'] ?? ''));
                                                                                        $left = $layer['left'] ?? null;
                                                                                        $top = $layer['top'] ?? null;
                                                                                        $width = $layer['width'] ?? null;
                                                                                        $height = $layer['height'] ?? null;
                                                                                        $rotation = $layer['rotation'] ?? null;
                                                                                        $fmt = function ($v) {
                                                                                            if ($v === null || $v === '') {
                                                                                                return '—';
                                                                                            }
                                                                                            if (! is_numeric($v)) {
                                                                                                return (string) $v;
                                                                                            }
                                                                                            $s = rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');

                                                                                            return $s === '' || $s === '-' ? '0' : $s;
                                                                                        };
                                                                                        $right = is_numeric($left) && is_numeric($width) ? ((float) $left + (float) $width) : null;
                                                                                    @endphp
                                                                                    <div style="font-size: 11px; line-height: 1.45; padding: 6px 8px; border-radius: 6px; background: rgba(30,41,59,0.45); border: 1px solid rgba(148,163,184,0.12);">
                                                                                        <div><span style="color:#94a3b8;">Position:</span> <b style="color:#e2e8f0;">{{ $position }}</b>@if (($layer['kind'] ?? '') !== '') <span style="color:#64748b;">({{ $layer['kind'] }})</span>@endif</div>
                                                                                        <div style="display:flex; flex-wrap:wrap; gap:6px 12px; margin-top:4px;">
                                                                                            <span><span style="color:#94a3b8;">Left:</span> <b style="color:#e2e8f0;">{{ $fmt($left) }}</b></span>
                                                                                            <span><span style="color:#94a3b8;">Top:</span> <b style="color:#e2e8f0;">{{ $fmt($top) }}</b></span>
                                                                                            <span><span style="color:#94a3b8;">Right:</span> <b style="color:#e2e8f0;">{{ $fmt($right) }}</b></span>
                                                                                            <span><span style="color:#94a3b8;">Width:</span> <b style="color:#e2e8f0;">{{ $fmt($width) }}</b></span>
                                                                                            <span><span style="color:#94a3b8;">Height:</span> <b style="color:#e2e8f0;">{{ $fmt($height) }}</b></span>
                                                                                            <span><span style="color:#94a3b8;">Rotation:</span> <b style="color:#e2e8f0;">{{ is_numeric($rotation) ? $fmt($rotation) . '°' : $fmt($rotation) }}</b></span>
                                                                                            <span><span style="color:#94a3b8;">Units:</span> <b style="color:#e2e8f0;">{{ $unit !== '' ? $unit : '—' }}</b></span>
                                                                                        </div>
                                                                                    </div>
                                                                                @endforeach
                                                                            </div>
                                                                        </div>
                                                                    @endif
                                                                </div>
                                                            @endforeach
                                                        </div>
                                                    @endif
                                                </div>
                                            </div>
                                        </details>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; flex-wrap:wrap; gap:10px;">
                <h3 style="margin:0;">Update Order Status</h3>
                @php
                    $targetDeleteId = $job->id ?? $order->id ?? null;
                @endphp
                @if($targetDeleteId)
                    <form method="POST" action="{{ route('crm.orders.destroy', $targetDeleteId) }}" onsubmit="return confirm('Are you sure you want to delete this order/job? It will be removed from all stages.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" style="display:inline-flex; align-items:center; gap:6px; padding:6px 12px; font-size:12px; font-weight:600; border-radius:6px; border:1px solid #ef4444; background:rgba(239, 68, 68, 0.1); color:#ef4444; cursor:pointer; transition:all 0.2s;" onmouseenter="this.style.background='#ef4444'; this.style.color='#ffffff';" onmouseleave="this.style.background='rgba(239, 68, 68, 0.1)'; this.style.color='#ef4444';">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                            Delete Order / Job
                        </button>
                    </form>
                @endif
            </div>
            @php
                $billingStatusLabel = strtoupper(str_replace('_', ' ', (string) ($billingChargeStatus ?? '')));
            @endphp
            <div id="billingRetrySection" style="display:flex; align-items:center; gap:10px; margin: 8px 0 12px;">
                @if (!empty($billingChargeStatus))
                    <span class="status-badge" style="font-size:11px;">
                        BILLING: {{ $billingStatusLabel }}
                    </span>
                @endif
                <button
                    id="retryBillingBtn"
                    type="button"
                    onclick="retryBilling()"
                    style="display: {{ !empty($showRetryBilling) ? 'inline-flex' : 'none' }}; align-items:center; justify-content:center; padding:8px 12px; border:none; border-radius:8px; background: linear-gradient(135deg, #0284c7, #2563eb); color:#fff; font-weight:600; cursor:pointer;">
                    Retry Billing
                </button>
            </div>

            <div class="ld-stepper" id="ldStepper">
                @php
                    // Always use order's fulfillment_status
                    $currStatus = isset($order) ? $order->fulfillment_status : null;
                @endphp
                <div class="step step-new {{ $currStatus === 'pending' ? 'active' : '' }}"
                    onclick="updateJobStatus('pending', this)" data-status="pending">NEW</div>
                <div class="step step-artwork {{ $currStatus === 'artwork_needed' ? 'active' : '' }}"
                    onclick="updateJobStatus('artwork_needed', this)" data-status="artwork_needed">ARTWORK NEEDED<span
                        class="asterisk">*</span></div>
                <div class="step step-production {{ $currStatus === 'in_production' ? 'active' : '' }}"
                    onclick="updateJobStatus('in_production', this)" data-status="in_production">IN PRODUCTION</div>
                <div class="step step-shipped {{ $currStatus === 'shipped' ? 'active' : '' }}"
                    onclick="updateJobStatus('shipped', this)" data-status="shipped">SHIPPED</div>
                <div class="step step-cancelled {{ in_array($currStatus, ['cancelled', 'failed', 'exception']) ? 'active' : '' }}"
                    onclick="updateJobStatus('cancelled', this)" data-status="cancelled">CANCELLED/EXCEPTION</div>
            </div>

            <style>
                .ld-stepper .step {
                    cursor: pointer;
                    transition: all 0.3s ease;
                    padding: 10px 15px;
                    border-radius: 4px;
                    background-color: #f0f0f0;
                    color: #333;
                    font-weight: 500;
                }

                .ld-stepper .step-new {
                    border-left: 4px solid #3B82F6;
                }

                .ld-stepper .step-artwork {
                    border-left: 4px solid #F59E0B;
                }

                .ld-stepper .step-production {
                    border-left: 4px solid #8B5CF6;
                }

                .ld-stepper .step-shipped {
                    border-left: 4px solid #10B981;
                }

                .ld-stepper .step-cancelled {
                    border-left: 4px solid #EF4444;
                }

                .ld-stepper .step.active {
                    font-weight: 700;
                    transform: scale(1.05);
                }

                .ld-stepper .step-new.active {
                    background-color: #DBEAFE;
                    color: #1E40AF;
                }

                .ld-stepper .step-artwork.active {
                    background-color: #FEF3C7;
                    color: #92400E;
                }

                .ld-stepper .step-production.active {
                    background-color: #EDE9FE;
                    color: #5B21B6;
                }

                .ld-stepper .step-shipped.active {
                    background-color: #DCFCE7;
                    color: #166534;
                }

                .ld-stepper .step-cancelled.active {
                    background-color: #FEE2E2;
                    color: #991B1B;
                }

                .ld-stepper .step:hover:not(.active) {
                    background-color: #e0e0e0;
                }

                .log-status-highlight {
                    display: inline-block;
                    padding: 2px 8px;
                    border-radius: 999px;
                    font-size: 11px;
                    font-weight: 700;
                    letter-spacing: 0.3px;
                    background: linear-gradient(135deg, #dbeafe, #bfdbfe);
                    color: #1e3a8a;
                    border: 1px solid #93c5fd;
                    margin: 0 2px;
                    text-transform: uppercase;
                }

                .log-status-info {
                    background: linear-gradient(135deg, #dbeafe, #bfdbfe);
                    color: #1e3a8a;
                    border-color: #93c5fd;
                }

                .log-status-warning {
                    background: linear-gradient(135deg, #fef3c7, #fde68a);
                    color: #92400e;
                    border-color: #f59e0b;
                }

                .log-status-success {
                    background: linear-gradient(135deg, #dcfce7, #bbf7d0);
                    color: #166534;
                    border-color: #34d399;
                }

                .log-status-danger {
                    background: linear-gradient(135deg, #fee2e2, #fecaca);
                    color: #991b1b;
                    border-color: #f87171;
                }
            </style>


            <div class="ld-tabs">
                <div class="tab active" onclick="switchTab('all')">All</div>

            </div>

            <div class="ld-content" id="tabContent">
                @forelse($activityLog as $activity)
                    @php
                        $actionText = (string) ($activity->action ?? '');
                        $actionHtml = e($actionText);
                        if (preg_match('/(?:updated status to|status updated to)\s+([a-z_]+)/i', $actionText, $matches)) {
                            $statusToken = $matches[1];
                            $statusLabel = strtoupper(str_replace('_', ' ', $statusToken));
                            $statusClass = match (strtolower($statusToken)) {
                                'artwork_needed', 'pending', 'new', 'processing' => 'log-status-warning',
                                'shipped', 'fulfilled', 'delivered' => 'log-status-success',
                                'cancelled', 'failed', 'exception' => 'log-status-danger',
                                default => 'log-status-info',
                            };
                            $actionHtml = preg_replace(
                                '/\b' . preg_quote($statusToken, '/') . '\b/i',
                                '<span class="log-status-highlight ' . $statusClass . '">' . e($statusLabel) . '</span>',
                                e($actionText),
                                1,
                            );
                        }
                    @endphp
                    <div class="ld-timeline-item">
                        <div class="ld-icon" aria-hidden="true"></div>
                        <div>
                            <b>{!! $actionHtml !!}: {{ $activity->model_type }}</b>
                            <p>{{ $activity->created_at->format('d M Y, g:i A') }}@if ($activity->user)
                                    , By {{ $activity->user->name }}
                                @endif
                            </p>
                        </div>
                    </div>
                    @empty
                    <div class="ld-timeline-item">
                        <div class="ld-icon" aria-hidden="true"></div>
                        <div>
                            <b>No activity recorded</b>
                            <p>This order/job has no activity log yet</p>
                        </div>
                    </div>
                    @endforelse
                </div>
                @if(method_exists($activityLog, 'hasPages') && $activityLog->hasPages())
                <div id="activityPagination" class="pagination" style="margin-top:12px;">
                    @if($activityLog->onFirstPage())
                        <button class="btn-pagination" disabled>Previous</button>
                    @else
                        <a href="{{ $activityLog->previousPageUrl() }}" class="btn-pagination">Previous</a>
                    @endif
                    <span class="page-info">Page {{ $activityLog->currentPage() }} of {{ $activityLog->lastPage() }}</span>
                    @if($activityLog->hasMorePages())
                        <a href="{{ $activityLog->nextPageUrl() }}" class="btn-pagination">Next</a>
                    @else
                        <button class="btn-pagination" disabled>Next</button>
                    @endif
                </div>
                @endif

            </div>
        </div>
        <script src="{{ asset('assets/js/script.js') }}"></script>
        <script>
            function loadCurrentOrderStatus() {
                const orderId = {{ $order->id ?? 'null' }};
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ||
                    document.querySelector('input[name="_token"]')?.value || '';

                if (!orderId) return;

                fetch(`/api/v1/get-order-status/${orderId}`, {
                        method: 'GET',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success && data.status) {
                            updateUIWithStatus(data.status);
                        }
                    })
                    .catch(error => console.error('Error loading status:', error));
            }

            function updateUIWithStatus(status) {
                document.querySelectorAll('.ld-stepper .step').forEach(step => {
                    step.classList.remove('active');
                });

                const activeStep = document.querySelector(`.ld-stepper .step[data-status="${status}"]`);
                if (activeStep) {
                    activeStep.classList.add('active');
                }

                const statusBadge = document.getElementById('statusBadge');
                if (statusBadge) {
                    const displayText = getStatusDisplayName(status);
                    statusBadge.textContent = displayText;
                    statusBadge.className = 'status-badge status-' + getStatusClassName(status);
                }
            }

            function getStatusDisplayName(status) {
                const statusMap = {
                    'pending': 'NEW',
                    'artwork_needed': 'ARTWORK NEEDED',
                    'in_production': 'IN PRODUCTION',
                    'shipped': 'SHIPPED',
                    'cancelled': 'CANCELLED/EXCEPTION',
                    'failed': 'CANCELLED/EXCEPTION',
                    'exception': 'CANCELLED/EXCEPTION'
                };
                return statusMap[status] || status.toUpperCase().replace(/_/g, ' ');
            }

            function getStatusClassName(status) {
                const classMap = {
                    'pending': 'pending',
                    'artwork_needed': 'artwork-needed',
                    'in_production': 'in-production',
                    'shipped': 'shipped',
                    'cancelled': 'cancelled',
                    'failed': 'cancelled',
                    'exception': 'cancelled',
                    'billing_pending': 'billing-pending',
                    'billing_required': 'billing-pending',
                    'billing_issue': 'billing-pending',
                    'payment_pending': 'billing-pending',
                    'payment_required': 'billing-pending'
                };
                return classMap[status] || status.replace(/_/g, '-');
            }

            document.addEventListener('DOMContentLoaded', loadCurrentOrderStatus);

            function retryBilling() {
                const orderId = {{ $order->id ?? 'null' }};
                const retryBtn = document.getElementById('retryBillingBtn');
                if (!orderId || !retryBtn) return;

                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ||
                    document.querySelector('input[name="_token"]')?.value || '';

                retryBtn.disabled = true;
                retryBtn.textContent = 'Retrying...';

                fetch('/api/v1/retry-billing', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        },
                        body: JSON.stringify({
                            order_id: orderId
                        })
                    })
                    .then(async response => {
                        const data = await response.json().catch(() => ({}));
                        if (!response.ok) {
                            throw new Error(data.message || 'Billing retry failed');
                        }
                        return data;
                    })
                    .then(data => {
                        const billingStatus = (data?.data?.billing_status || '').toString().trim();
                        const showRetry = Boolean(data?.data?.show_retry_button);

                        if (billingStatus) {
                            const section = document.getElementById('billingRetrySection');
                            let badge = section ? section.querySelector('.status-badge') : null;
                            if (!badge && section) {
                                badge = document.createElement('span');
                                badge.className = 'status-badge';
                                badge.style.fontSize = '11px';
                                section.prepend(badge);
                            }
                            if (badge) {
                                badge.textContent = `BILLING: ${billingStatus.replace(/_/g, ' ').toUpperCase()}`;
                            }
                        }

                        retryBtn.style.display = showRetry ? 'inline-flex' : 'none';
                        retryBtn.textContent = 'Retry Billing';
                        retryBtn.disabled = false;

                        refreshActivityLog(orderId, 'order');

                        if (typeof showNotification === 'function') {
                            showNotification(data.message || 'Billing updated successfully.', 'success');
                        } else {
                            window.crmAlert(data.message || 'Billing updated successfully.', 'success');
                        }
                    })
                    .catch(error => {
                        retryBtn.disabled = false;
                        retryBtn.textContent = 'Retry Billing';
                        window.crmAlert(error.message || 'Billing retry failed', 'error');
                    });
            }

            function updateJobStatus(newStatus, element) {
                const orderId = {{ $order->id ?? 'null' }};

                if (!orderId) return;

                document.querySelectorAll('.ld-stepper .step').forEach(step => {
                    step.classList.remove('active');
                });

                element.classList.add('active');

                const id = orderId;
                const type = 'order';

                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ||
                    document.querySelector('input[name="_token"]')?.value || '';

                fetch(`/api/v1/update-status`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        },
                        body: JSON.stringify({
                            id: id,
                            type: type,
                            status: newStatus
                        })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            console.log('Status updated successfully');

                            document.querySelectorAll('.ld-stepper .step').forEach(step => {
                                step.classList.remove('active');
                            });

                            const activeStep = document.querySelector(`.ld-stepper .step[data-status="${newStatus}"]`);
                            if (activeStep) {
                                activeStep.classList.add('active');
                            }

                            const statusBadge = document.getElementById('statusBadge');
                            if (statusBadge) {
                                const displayText = getStatusDisplayName(newStatus);
                                statusBadge.textContent = displayText;
                                statusBadge.className = 'status-badge status-' + getStatusClassName(newStatus);
                            }

                            refreshActivityLog(id, type);

                            if (typeof showNotification === 'function') {
                                showNotification('Status updated successfully', 'success');
                            }
                        } else {
                            window.crmAlert('Error updating status: ' + (data.message || 'Unknown error'), 'error');
                            document.querySelectorAll('.ld-stepper .step').forEach(step => {
                                step.classList.remove('active');
                            });
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        window.crmAlert('Error updating status', 'error');
                        document.querySelectorAll('.ld-stepper .step').forEach(step => {
                            step.classList.remove('active');
                        });
                    });
            }
            function refreshActivityLog(id, type, page = 1) {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

                fetch(`/api/v1/get-activity-log`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        },
                        body: JSON.stringify({
                            id: id,
                            type: type,
                            page: page,
                            per_page: 10
                        })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            updateActivityContent(data.activities, data.pagination, id, type);
                        }
                    })
                    .catch(error => {
                        console.error('Error refreshing activity log:', error);
                    });
            }

            function updateActivityContent(activities, pagination, id, type) {
                const tabContent = document.getElementById('tabContent');
                const paginationNode = document.getElementById('activityPagination');

                if (!activities || activities.length === 0) {
                    tabContent.innerHTML = `
                    <div class="ld-timeline-item">
                        <div class="ld-icon" aria-hidden="true"></div>
                        <div>
                            <b>No activity recorded</b>
                            <p>This order/job has no activity log yet</p>
                        </div>
                    </div>
                `;
                    if (paginationNode) paginationNode.innerHTML = '';
                    return;
                }

                let html = '';
                activities.forEach(activity => {
                    const date = new Date(activity.created_at);
                    const formattedDate = date.toLocaleDateString('en-US', {
                        day: 'numeric',
                        month: 'short',
                        year: 'numeric'
                    }) + ', ' + date.toLocaleTimeString('en-US', {
                        hour: '2-digit',
                        minute: '2-digit'
                    });

                    const userName = activity.user ? activity.user.name : 'System';
                    const actionHtml = formatActivityAction(activity.action || '');
                    const modelType = escapeHtml(activity.model_type || '');

                    html += `
                    <div class="ld-timeline-item">
                        <div class="ld-icon" aria-hidden="true"></div>
                        <div>
                            <b>${actionHtml}: ${modelType}</b>
                            <p>${formattedDate}, By ${userName}</p>
                        </div>
                    </div>
                `;
                });

                tabContent.innerHTML = html;
                if (!paginationNode) return;
                if (!pagination || (pagination.last_page || 1) <= 1) {
                    paginationNode.innerHTML = '';
                    return;
                }

                const current = pagination.current_page || 1;
                const last = pagination.last_page || 1;
                const prevDisabled = current <= 1 ? 'disabled' : '';
                const nextDisabled = current >= last ? 'disabled' : '';

                paginationNode.innerHTML = `
                    <button class="btn-pagination" ${prevDisabled} onclick="refreshActivityLog(${id}, '${type}', ${current - 1})">Previous</button>
                    <span class="page-info">Page ${current} of ${last}</span>
                    <button class="btn-pagination" ${nextDisabled} onclick="refreshActivityLog(${id}, '${type}', ${current + 1})">Next</button>
                `;
            }

            function escapeHtml(value) {
                const div = document.createElement('div');
                div.textContent = value ?? '';
                return div.innerHTML;
            }

            function formatActivityAction(action) {
                const safeAction = escapeHtml(action || '');
                const statusMatch = (action || '').match(/(?:updated status to|status updated to)\s+([a-z_]+)/i);
                if (!statusMatch || !statusMatch[1]) return safeAction;

                const statusToken = statusMatch[1];
                const statusLabel = escapeHtml(statusToken.replace(/_/g, ' ').toUpperCase());
                const tokenRegex = new RegExp(`\\b${statusToken}\\b`, 'i');
                const statusClass = getLogStatusClass(statusToken);

                return safeAction.replace(
                    tokenRegex,
                    `<span class="log-status-highlight ${statusClass}">${statusLabel}</span>`
                );
            }

            function getLogStatusClass(statusToken) {
                const key = (statusToken || '').toLowerCase();
                if (['artwork_needed', 'pending', 'new', 'processing'].includes(key)) return 'log-status-warning';
                if (['shipped', 'fulfilled', 'delivered'].includes(key)) return 'log-status-success';
                if (['cancelled', 'failed', 'exception'].includes(key)) return 'log-status-danger';
                return 'log-status-info';
            }
            function switchTab(tabName) {
                document.querySelectorAll('.ld-tabs .tab').forEach(tab => {
                    tab.classList.remove('active');
                });
                event.target.classList.add('active');
                const content = document.getElementById('tabContent');
                if (tabName === 'all') {
                    content.style.display = 'block';
                } else if (tabName === 'activity') {
                    content.style.display = 'block';
                }
            }
        </script>
    @endsection
