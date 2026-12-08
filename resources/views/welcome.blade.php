<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#059669">
    <link rel="manifest" href="/manifest.webmanifest">
    <title>HAMS — Hybrid Accounting Management System</title>
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
</head>
<body class="antialiased bg-slate-50">
    <div id="app" data-meta="{{ json_encode([
        'appName' => config('app.name'),
        'deploymentMode' => config('hams.deployment_mode'),
        'phpVersion' => PHP_VERSION,
        'laravelVersion' => app()->version(),
        'defaultCurrency' => config('hams.accounting.default_functional_currency'),
        'monetaryScale' => config('hams.accounting.monetary_scale'),
        'domains' => config('hams.domains'),
    ]) }}"></div>
    <script>
      if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
      }
    </script>
</body>
</html>
