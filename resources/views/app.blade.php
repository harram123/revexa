<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" type="image/png" href="{{ asset('branding/vma-mark.png') }}">
    <title>VMA SERVICES</title>
    <link rel="stylesheet" href="{{ request()->getBasePath() }}/workspace/workspace-skeleton-v4.css">
    <script defer src="{{ request()->getBasePath() }}/workspace/workspace-skeleton-v4.js?v=2"></script>
    @viteReactRefresh
    @vite('resources/js/main.jsx')
    <link rel="stylesheet" href="{{ request()->getBasePath() }}/workspace/professional-ui-v1.css?v=4">
</head>
<body>
    <div id="root"><main class="loading" role="status">Loading VMA SERVICES… <a href="">Reload workspace</a></main></div>
    <div id="crm-workspace-skeleton-v4" hidden role="status" aria-live="polite" aria-atomic="true">
        <span class="crm-skeleton-sr" data-crm-loader-label>Loading workspace…</span>
        <div class="crm-skeleton-content" aria-hidden="true">
            <div class="crm-skeleton-heading">
                <i class="crm-sk-bar crm-sk-kicker"></i>
                <i class="crm-sk-bar crm-sk-title"></i>
                <i class="crm-sk-bar crm-sk-description"></i>
            </div>
            <div class="crm-sk-cards">
                <div class="crm-sk-card"><i class="crm-sk-icon"></i><div><i class="crm-sk-bar crm-sk-caption"></i><i class="crm-sk-bar crm-sk-value"></i></div></div>
                <div class="crm-sk-card"><i class="crm-sk-icon"></i><div><i class="crm-sk-bar crm-sk-caption"></i><i class="crm-sk-bar crm-sk-value"></i></div></div>
                <div class="crm-sk-card"><i class="crm-sk-icon"></i><div><i class="crm-sk-bar crm-sk-caption"></i><i class="crm-sk-bar crm-sk-value"></i></div></div>
                <div class="crm-sk-card"><i class="crm-sk-icon"></i><div><i class="crm-sk-bar crm-sk-caption"></i><i class="crm-sk-bar crm-sk-value"></i></div></div>
            </div>
            <div class="crm-sk-table">
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w36"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w49"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w64"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w45"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w55"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w42"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w61"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
                <div class="crm-sk-row"><i class="crm-sk-avatar"></i><i class="crm-sk-bar crm-sk-name crm-sk-w38"></i><i class="crm-sk-bar crm-sk-short"></i><i class="crm-sk-bar crm-sk-pill"></i></div>
            </div>
        </div>
    </div>
    <noscript>JavaScript is required to use VMA SERVICES.</noscript>
</body>
</html>
