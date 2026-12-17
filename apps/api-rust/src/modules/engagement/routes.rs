use laravel::prelude::Router;

use super::handlers::{
    continue_watch, customer_engagement, customer_reminders, reviews, watch_history, watchlist_mutations,
};
use crate::modules::engagement::handlers::viewer_lists;

pub(crate) fn routes(route: &mut Router) {
    route.get("/get-rating", reviews::index);
    route.post("/save-rating", reviews::save);
    route.post("/delete-rating", reviews::delete);
    route.post("/save-review", reviews::save);
    route.post("/delete-review", reviews::delete);
    route.post("/save-reminder", customer_reminders::save);
    route.post("/delete-reminder", customer_reminders::delete);
    route.post("/save-likes", customer_engagement::save_like);
    route.post("/save-entertainment-views", customer_engagement::save_view);
    route.post("/save-download", customer_engagement::save_download);
    route.post("/delete-download", customer_engagement::delete_download);
    route.get("/v3/watch-list", viewer_lists::watch_list);
    route.post("/save-watchlist", watchlist_mutations::save);
    route.post("/delete-watchlist", watchlist_mutations::delete);
    route.post("/save-watch-content", watch_history::store);
    route.post("/save-continuewatch", continue_watch::store);
    route.post("/delete-continuewatch", continue_watch::destroy);
    route.get("/v3/continuewatch-list", continue_watch::index);
}
