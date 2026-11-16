<?php
/** Wholesale applications and fresh, server-side approval checks. */

defined('ABSPATH') || exit;

require_once __DIR__ . '/maruderm-application-password-guard.php';

require_once __DIR__ . '/maruderm-wholesale/class-user-lock.php';
require_once __DIR__ . '/maruderm-wholesale/class-notification-config.php';
require_once __DIR__ . '/maruderm-wholesale/class-notification-queue.php';
require_once __DIR__ . '/maruderm-wholesale/class-notifications.php';
require_once __DIR__ . '/maruderm-wholesale/class-notification-admin.php';
require_once __DIR__ . '/maruderm-wholesale/class-application-store.php';
require_once __DIR__ . '/maruderm-wholesale/class-access-policy.php';
require_once __DIR__ . '/maruderm-wholesale/class-rest-controller.php';
require_once __DIR__ . '/maruderm-wholesale/class-admin-controller.php';
require_once __DIR__ . '/maruderm-wholesale/class-catalog-projection.php';
require_once __DIR__ . '/maruderm-wholesale/class-catalog-repository.php';
require_once __DIR__ . '/maruderm-wholesale/class-catalog-controller.php';
require_once __DIR__ . '/maruderm-wholesale/class-enquiry-repository.php';
require_once __DIR__ . '/maruderm-wholesale/class-enquiry-service.php';
require_once __DIR__ . '/maruderm-wholesale/class-enquiry-controller.php';
require_once __DIR__ . '/maruderm-wholesale/class-auth-controller.php';
require_once __DIR__ . '/maruderm-wholesale/class-quote-repository.php';
require_once __DIR__ . '/maruderm-wholesale/class-quote-service.php';
require_once __DIR__ . '/maruderm-wholesale/class-quote-controller.php';
require_once __DIR__ . '/maruderm-wholesale/class-quote-admin.php';

$marudermWholesaleLock = new \Maruderm\Wholesale\UserLock($wpdb, DB_NAME);
(new \Maruderm\Wholesale\AuthController(\Maruderm\Auth\ApplicationPasswordGuard::current()))->boot();
$marudermWholesaleMailConfig = new \Maruderm\Wholesale\NotificationConfig();
$marudermWholesaleMailQueue = new \Maruderm\Wholesale\NotificationQueue($wpdb);
$marudermWholesaleNotifications = new \Maruderm\Wholesale\Notifications(
    $marudermWholesaleMailConfig, $marudermWholesaleMailQueue, $marudermWholesaleLock
);
$marudermWholesaleStore = new \Maruderm\Wholesale\ApplicationStore(
    $marudermWholesaleLock, $marudermWholesaleNotifications
);
$marudermWholesaleAccess = new \Maruderm\Wholesale\AccessPolicy($marudermWholesaleStore);
$marudermWholesaleRest = new \Maruderm\Wholesale\RestController($marudermWholesaleStore, $marudermWholesaleAccess);
$marudermWholesaleAdmin = new \Maruderm\Wholesale\AdminController($marudermWholesaleStore, $marudermWholesaleAccess);
$marudermWholesaleAccess->boot();
$marudermWholesaleRest->boot();
$marudermWholesaleAdmin->boot();

add_action('plugins_loaded', static function () use ($marudermWholesaleStore, $marudermWholesaleAccess, $marudermWholesaleLock, $marudermWholesaleNotifications, $marudermWholesaleMailConfig, $marudermWholesaleMailQueue, $wpdb): void {
    $identities = class_exists(\Maruderm\Multilingual\ProductIdentityResolver::class)
        ? new \Maruderm\Multilingual\ProductIdentityResolver() : null;
    $taxonomy = class_exists(\Maruderm\Multilingual\TaxonomyPresentationResolver::class)
        ? new \Maruderm\Multilingual\TaxonomyPresentationResolver() : null;
    $catalog = new \Maruderm\Wholesale\CatalogRepository(new \Maruderm\Wholesale\CatalogProjection($identities, $taxonomy));
    (new \Maruderm\Wholesale\CatalogController($catalog))->boot();
    $enquiries = new \Maruderm\Wholesale\EnquiryRepository($wpdb);
    $enquiries->boot();
    $quotes = new \Maruderm\Wholesale\QuoteRepository($wpdb);
    $quotes->boot();
    $marudermWholesaleNotifications->sources($marudermWholesaleStore, $enquiries, $quotes);
    (new \Maruderm\Wholesale\NotificationAdmin($marudermWholesaleNotifications, $marudermWholesaleMailQueue, $marudermWholesaleMailConfig, $marudermWholesaleAccess))->boot();
    $quoteService = new \Maruderm\Wholesale\QuoteService(
        $enquiries, $quotes, $marudermWholesaleStore, $marudermWholesaleAccess, $marudermWholesaleLock, $marudermWholesaleNotifications
    );
    (new \Maruderm\Wholesale\QuoteController($quoteService, $marudermWholesaleAccess))->boot();
    (new \Maruderm\Wholesale\QuoteAdmin($quoteService, $marudermWholesaleAccess))->boot();
    (new \Maruderm\Wholesale\EnquiryController(new \Maruderm\Wholesale\EnquiryService(
        $enquiries, $catalog, $marudermWholesaleStore, $marudermWholesaleLock, $marudermWholesaleNotifications
    ), $marudermWholesaleAccess))->boot();
});
unset($marudermWholesaleStore, $marudermWholesaleAccess, $marudermWholesaleRest, $marudermWholesaleAdmin, $marudermWholesaleLock, $marudermWholesaleNotifications, $marudermWholesaleMailConfig, $marudermWholesaleMailQueue);
