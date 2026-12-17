use laravel::prelude::Router;

use super::handlers::search_history;
use crate::modules::search::handlers::search;

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/get-search-data", search::index);
    route.get("/v3/get-search", search::index);
    route.post("/save-search", search_history::save);
    route.get("/delete-search", search_history::delete);
    route.get("/search-list", search_history::index);
    route.get("/v3/search-list", search_history::index);
    route.get("/popular-search-list", search_history::popular);
    route.get("/v3/popular-search-list", search_history::popular);
}
