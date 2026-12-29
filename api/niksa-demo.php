<?php
/**
 * پل عمومی دموی فروش نیکسا.
 * کلید پروژه را در مرورگر افشا نمی‌کند و درخواست را به chat.php می‌سپارد.
 * پس از پایان دمو می‌توان این فایل و صفحه public/niksa-demo.html را حذف کرد.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ProjectStore.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJson(['error' => 'فقط متد POST مجاز است.'], 405);
}

$store = new ProjectStore();
$project = $store->findById('proj_420c501848c2');
if (!$project || empty($project['active']) || empty($project['api_key'])) {
    sendJson(['error' => 'پروژه فروش نیکسا فعال نیست.'], 503);
}

// کلید فقط در حافظه سرور تزریق می‌شود و هرگز به صفحه یا پاسخ API نمی‌رود.
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$project['api_key'];
unset($_SERVER['HTTP_X_API_KEY']);

require __DIR__ . '/chat.php';
