use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use crate::http::handlers::{
    playback_diagnostics, playback_media, playback_sessions, purchase_checks,
};

pub(crate) fn routes(route: &mut Router) {
    route
        .post("/playback/sessions/{session_id}/end", playback_sessions::end)
        .middleware(Throttle::per_minute(30));
    route
        .post("/v3/playback/sessions/{session_id}/end", playback_sessions::end)
        .middleware(Throttle::per_minute(30));
    route
        .post(
            "/v3/playback/sessions/{session_id}/heartbeat",
            playback_sessions::heartbeat,
        )
        .middleware(Throttle::per_minute(120));
    route.post("/start-date", playback_sessions::start_ppv_window);
    route
        .post("/v3/playback/details", playback_sessions::details)
        .middleware(Throttle::per_minute(30));
    route.get("/v3/playback/bunny-manifest/{asset_id}", playback_media::bunny_manifest);
    route.get("/v3/playback/media/{asset_id}/{*file}", playback_media::show);
    route.get("/check-movie-purchase", purchase_checks::check_movie);
    route.get("/check-episode-purchase", purchase_checks::check_episode);
    route
        .post("/v3/playback/diagnostics", playback_diagnostics::store)
        .middleware(Throttle::per_minute(30));
}
