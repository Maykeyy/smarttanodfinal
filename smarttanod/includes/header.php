<?php
/**
 * SmartTanod - Header Include
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($pageTitle ?? 'SmartTanod') ?> - SmartTanod</title>
    <meta name="description" content="SmartTanod - Barangay Incident Monitoring System">
    <meta name="app-url" content="<?= APP_URL ?>">
    <!-- CDN preconnect for faster resource loading -->
    <link rel="preconnect" href="https://cdn.tailwindcss.com" crossorigin>
    <link rel="preconnect" href="https://unpkg.com" crossorigin>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://fonts.googleapis.com" crossorigin>
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="dns-prefetch" href="https://cdn.tailwindcss.com">
    <link rel="dns-prefetch" href="https://unpkg.com">
    <link rel="dns-prefetch" href="https://cdn.jsdelivr.net">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: { 50:'#eff6ff',100:'#dbeafe',200:'#bfdbfe',300:'#93c5fd',400:'#60a5fa',500:'#3b82f6',600:'#2563eb',700:'#1d4ed8',800:'#1e40af',900:'#1e3a8a' },
                        dark: { 50:'#f8fafc',100:'#f1f5f9',200:'#e2e8f0',300:'#cbd5e1',400:'#94a3b8',500:'#64748b',600:'#475569',700:'#334155',800:'#1e293b',900:'#0f172a' }
                    }
                }
            }
        }
    </script>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@turf/turf@7/turf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="<?= APP_URL ?>/includes/i18n.js"></script>
    <script src="<?= APP_URL ?>/includes/validation.js" defer></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; }
        .sidebar-link { transition: all 0.2s ease; }
        .sidebar-link:hover, .sidebar-link.active { background: rgba(59, 130, 246, 0.1); color: #3b82f6; border-left: 3px solid #3b82f6; }
        .fade-in { animation: fadeIn 0.3s ease-in; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        .stat-card { transition: transform 0.2s ease, box-shadow 0.2s ease; }
        .stat-card:hover { transform: translateY(-2px); box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1); }
        .glass { background: rgba(255, 255, 255, 0.8); backdrop-filter: blur(10px); }

        /* ─── Print-Only Stylesheet ─── */
        @media print {
            body { background: #fff !important; }
            aside#sidebar, header.sticky, #sidebarOverlay,
            .fade-in > :not(#reportPreviewContent):not(#hearingLetterContent),
            .gov-modal-overlay, #st-disconnect-overlay,
            nav, .flash-message { display: none !important; }
            main { margin-left: 0 !important; }
            .p-6 { padding: 0 !important; }
        }

        /* ─── Unified z-index scale ─── */
        .leaflet-container { z-index: 0 !important; isolation: isolate; }

        /* ─── Modal transition system ─── */
        .modal-backdrop { transition: opacity 0.2s ease; }
        .modal-panel { transition: opacity 0.2s ease, transform 0.2s ease; }

        /* ─── Modal scroll containment ─── */
        .modal-scrollable { overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; }

        /* ─── Hidden print iframe ─── */
        #smarttanod-print-frame { position: fixed; left: -9999px; top: -9999px; width: 0; height: 0; border: none; }

        /* ─── Mobile Responsive ─── */
        @media (max-width: 768px) {
            /* Tables: horizontal scroll */
            .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; }
            table { min-width: 600px; }

            /* Stacked grid on mobile */
            .grid-cols-2, .grid-cols-3, .grid-cols-4,
            .sm\:grid-cols-2, .md\:grid-cols-3, .lg\:grid-cols-3, .xl\:grid-cols-4 {
                grid-template-columns: 1fr !important;
            }

            /* Stats: keep 2-column on mobile for compact view */
            .stats-grid,
            .grid.grid-cols-2.sm\:grid-cols-2.lg\:grid-cols-5 {
                grid-template-columns: repeat(2, 1fr) !important;
            }

            /* Forms: full-width stacked */
            .flex-wrap.gap-4 { flex-direction: column; }
            .flex-wrap.gap-4 > * { width: 100%; }
            .flex-wrap.gap-3 { flex-direction: column; }
            .flex-wrap.gap-3 > * { width: 100%; }
            .flex-wrap.gap-2 { flex-wrap: wrap; }

            /* Modals: full-width on mobile */
            .fixed.inset-0 .max-w-md,
            .fixed.inset-0 .max-w-lg,
            .fixed.inset-0 .max-w-xl,
            .fixed.inset-0 .max-w-2xl { max-width: calc(100vw - 1.5rem); }
            .fixed.inset-0 .max-h-\[80vh\],
            .fixed.inset-0 .max-h-\[90vh\] { max-height: 90vh; overflow-y: auto; }
            .gov-modal { max-width: calc(100vw - 2rem) !important; }
            .gov-modal-lg { max-width: calc(100vw - 2rem) !important; }

            /* Touch-friendly tap targets */
            button, a, select, input[type="checkbox"] { min-height: 44px; }

            /* Page content padding */
            .p-6 { padding: 1rem; }
            .px-6 { padding-left: 1rem; padding-right: 1rem; }
            .px-5 { padding-left: 0.75rem; padding-right: 0.75rem; }

            /* Map responsive height */
            #map, .leaflet-container, #dashboardMap { min-height: 280px; max-height: 50vh; }
            .h-\[520px\] { height: auto !important; min-height: 280px; max-height: 50vh; }

            /* Dashboard charts: full width */
            .chart-container { width: 100% !important; }

            /* Top bar: compact */
            header.sticky .text-lg { font-size: 0.875rem; }

            /* Side-by-side layouts: stack */
            .lg\:grid-cols-3 { grid-template-columns: 1fr !important; }
            .lg\:col-span-1, .lg\:col-span-2 { grid-column: span 1 !important; }
            .lg\:grid-cols-2 { grid-template-columns: 1fr !important; }

            /* Calendar grid: responsive cells */
            .grid-cols-7 .min-h-\[100px\] { min-height: 80px; }
            .grid-cols-7 { font-size: 0.75rem; }

            /* Action button groups: proper wrapping */
            .flex.flex-wrap.items-center.gap-2 {
                flex-wrap: wrap;
                gap: 0.5rem;
            }
            .flex.flex-wrap.items-center.gap-2 > * {
                width: auto;
                min-width: auto;
            }

            /* Filter bar controls: stack properly */
            .flex.flex-wrap.gap-3.items-end {
                flex-direction: column;
                align-items: stretch;
            }
            .flex.flex-wrap.gap-3.items-end > div {
                width: 100%;
            }
            .flex.flex-wrap.gap-3.items-end select,
            .flex.flex-wrap.gap-3.items-end input {
                width: 100%;
            }

            /* Tables: ensure overflow scrolling */
            .overflow-x-auto { -webkit-overflow-scrolling: touch; }
            .overflow-x-auto table { min-width: 550px; }

            /* Predictive analytics: 2-col stat cards */
            .grid.grid-cols-2.sm\:grid-cols-2.lg\:grid-cols-5 {
                grid-template-columns: repeat(2, 1fr) !important;
            }

            /* Chart canvas min heights */
            canvas { min-height: 200px; }

            /* Dashboard map legend: collapsible */
            .hidden.sm\:flex { display: none !important; }

            /* Dashboard map controls: wrap */
            .flex.items-center.gap-3 { flex-wrap: wrap; }

            /* Download/preview modals: full-screen on mobile */
            .fixed.inset-4, .fixed[class*="inset-4"] { inset: 0.25rem !important; }
            .fixed .formal-letter { padding: 1rem !important; font-size: 0.75rem !important; }

            /* Report preview: scale for mobile */
            #reportPreviewContent, #hearingLetterContent, #endorsementLetterContent {
                padding: 24px 20px !important;
                min-height: auto !important;
                font-size: 12px !important;
            }

            /* Signature blocks: stack on mobile */
            #reportPreviewContent .flex.justify-between,
            #hearingLetterContent .flex.justify-between {
                flex-direction: column !important;
                gap: 1.5rem !important;
            }

            /* Action buttons: wrap on mobile */
            .flex.items-center.gap-2 {
                flex-wrap: wrap;
            }

            /* Signature sections: stack */
            .grid.grid-cols-2.gap-8 { grid-template-columns: 1fr !important; gap: 1rem !important; }

            /* Reports page: full-width controls */
            .flex.items-end.gap-4 { flex-direction: column; align-items: stretch; }
            .flex.items-end.gap-4 > * { width: 100%; }

            /* Evidence gallery: 1-col on mobile */
            .grid.grid-cols-2.md\:grid-cols-3.lg\:grid-cols-4 { grid-template-columns: 1fr !important; }

            /* Patrol calendar: compact cells */
            .grid.grid-cols-7 { gap: 1px; }
            .grid.grid-cols-7 > div { padding: 4px; }

            /* Calendar patrol entries: tighter */
            .grid.grid-cols-7 .text-xs.px-1\.5.py-1 {
                font-size: 9px;
                padding: 2px 4px;
                line-height: 1.2;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            /* Patrol action buttons: wrapping */
            .flex.flex-wrap.items-center.justify-between.mb-6 {
                flex-direction: column;
                align-items: stretch;
                gap: 0.75rem;
            }
            .flex.flex-wrap.items-center.justify-between.mb-6 > .flex {
                justify-content: center;
            }

            /* ─── Leaflet map z-index containment ─── */
            .leaflet-container {
                z-index: 0 !important;
                isolation: isolate;
            }

            /* Disable map interaction when sidebar is open */
            body.sidebar-open .leaflet-container {
                pointer-events: none;
            }
            body.sidebar-open .leaflet-container * {
                pointer-events: none !important;
            }
        }

        @media (max-width: 480px) {
            /* Extra small screens */
            .text-2xl { font-size: clamp(1.125rem, 4vw, 1.25rem); }
            .text-lg { font-size: clamp(0.875rem, 3.5vw, 1rem); }
            .text-3xl { font-size: clamp(1.25rem, 5vw, 1.5rem); }

            /* Calendar: more compact for small screens */
            .grid-cols-7 .min-h-\[100px\] { min-height: 50px; padding: 3px; }
            .grid-cols-7 .text-xs { font-size: 9px; }

            /* Option A: Hide patrol text entries, show dot indicators only */
            .grid.grid-cols-7 .patrol-entry-text {
                display: none !important;
            }
            .grid.grid-cols-7 .patrol-dot-indicator {
                display: flex !important;
            }

            /* Calendar day number: smaller */
            .grid.grid-cols-7 .text-xs.font-semibold {
                font-size: 10px;
            }

            /* +more badge: smaller */
            .grid.grid-cols-7 .patrol-more-badge {
                font-size: 8px;
            }

            /* Day detail modal: full-screen on mobile */
            #dayDetailModal .bg-white {
                max-width: 100vw !important;
                max-height: 95vh !important;
                margin: 0.5rem;
                border-radius: 0.75rem;
            }

            /* Stats grid: still 2-col */
            .stats-grid { grid-template-columns: repeat(2, 1fr) !important; }

            /* Smaller padding on cards */
            .p-5 { padding: 0.875rem; }
            .p-4 { padding: 0.75rem; }

            /* Map even smaller */
            #dashboardMap, .h-\[520px\] { min-height: 220px; max-height: 40vh; }

            /* Peak hours bars: compact text */
            .space-y-2 .text-xs { font-size: 10px; }
        }

        /* ─── Government-Style Modal System ─── */
        .gov-modal-overlay {
            position: fixed; inset: 0; z-index: 9999;
            background: rgba(0,0,0,0.4);
            display: flex; align-items: center; justify-content: center;
            animation: govFadeIn 0.15s ease-out;
            padding: 1rem;
        }
        .gov-modal {
            background: #ffffff;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            width: 100%; max-width: 420px;
            box-shadow: 0 4px 24px rgba(0,0,0,0.12);
            animation: govSlideIn 0.15s ease-out;
            font-family: 'Inter', sans-serif;
        }
        .gov-modal-header {
            padding: 16px 20px;
            border-bottom: 1px solid #e5e7eb;
            display: flex; align-items: center; justify-content: space-between;
        }
        .gov-modal-title {
            font-size: 15px; font-weight: 600; color: #1f2937;
            margin: 0; line-height: 1.4;
        }
        .gov-modal-close {
            background: none; border: none; cursor: pointer;
            color: #9ca3af; padding: 4px; border-radius: 4px;
            transition: all 0.15s;
            display: flex; align-items: center; justify-content: center;
        }
        .gov-modal-close:hover { background: #f3f4f6; color: #374151; }
        .gov-modal-body {
            padding: 16px 20px;
            font-size: 14px; line-height: 1.6; color: #4b5563;
        }
        .gov-modal-footer {
            padding: 12px 20px;
            border-top: 1px solid #e5e7eb;
            display: flex; justify-content: flex-end; gap: 8px;
        }
        .gov-btn {
            padding: 8px 16px; border-radius: 6px;
            font-size: 13px; font-weight: 500;
            cursor: pointer; border: 1px solid transparent;
            transition: all 0.15s; line-height: 1.4;
            display: inline-flex; align-items: center; gap: 6px;
        }
        .gov-btn-cancel {
            background: #ffffff; color: #374151;
            border-color: #d1d5db;
        }
        .gov-btn-cancel:hover { background: #f9fafb; }
        .gov-btn-primary {
            background: #2563eb; color: #ffffff;
            border-color: #2563eb;
        }
        .gov-btn-primary:hover { background: #1d4ed8; }
        .gov-btn-danger {
            background: #dc2626; color: #ffffff;
            border-color: #dc2626;
        }
        .gov-btn-danger:hover { background: #b91c1c; }
        .gov-btn-success {
            background: #16a34a; color: #ffffff;
            border-color: #16a34a;
        }
        .gov-btn-success:hover { background: #15803d; }
        .gov-btn-warning {
            background: #d97706; color: #ffffff;
            border-color: #d97706;
        }
        .gov-btn-warning:hover { background: #b45309; }
        @keyframes govFadeIn { from { opacity: 0; } to { opacity: 1; } }
        @keyframes govSlideIn { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }

        /* ─── Government-Style Form Modals ─── */
        .gov-modal-lg { max-width: 480px; }
        .gov-form-group { margin-bottom: 12px; }
        .gov-form-label {
            display: block; font-size: 12px; font-weight: 500;
            color: #374151; margin-bottom: 4px;
        }
        .gov-form-input {
            width: 100%; padding: 8px 12px;
            border: 1px solid #d1d5db; border-radius: 6px;
            font-size: 13px; color: #1f2937; outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .gov-form-input:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 2px rgba(37,99,235,0.1);
        }
        .gov-form-hint {
            font-size: 11px; color: #9ca3af; margin-top: 2px;
        }

        /* ─── DBSCAN Cluster Visualization ─── */
        @keyframes dbscanPulse {
            0% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.4); }
            70% { box-shadow: 0 0 0 15px rgba(239, 68, 68, 0); }
            100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
        }
        .dbscan-pulse {
            animation: dbscanPulse 2s ease-out infinite;
        }
        .cluster-tooltip .leaflet-tooltip-content {
            font-family: 'Inter', sans-serif;
        }
    </style>
</head>
<body class="bg-gray-50 text-dark-800">
