use laravel::prelude::Router;

use super::handlers;

pub fn routes(route: &mut Router) {
    route.get("/genre-list", handlers::index);
}
