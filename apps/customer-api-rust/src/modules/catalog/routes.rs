use laravel::prelude::Router;

use crate::modules::catalog::handlers::{cast_crew, catalog, episodes, videos};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/movie-list", catalog::movies);
    route.get("/v3/tvshow-list", catalog::tv_shows);
    route.get("/v3/content-list", catalog::content_list);
    route.get("/v3/video-list", videos::index);
    super::genres::routes::routes(route);
    route.get("/castcrew-list", cast_crew::index);
    route.get("/v3/cast-details", cast_crew::show);
    route.get("/v3/episode-list", episodes::index);
}
