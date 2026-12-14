use laravel::prelude::Router;

use crate::http::handlers::customer_notifications;

pub(crate) fn routes(route: &mut Router) {
    route.get("/notification-count", customer_notifications::unread_count);
    route.post("/notification-mark-all-read", customer_notifications::mark_all_read);
    route.post("/notification/{id}/mark-read", customer_notifications::mark_read);
    route.post("/v3/delete-notification", customer_notifications::delete);
    route.get("/notification-list", customer_notifications::index);
}
