use laravel::prelude::Router;

use crate::modules::live_tv::handlers::live_tv;

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/livetv-dashboard", live_tv::dashboard);
    route.get("/v3/channel-list", live_tv::channel_list);
    route.get("/channel-list", live_tv::channel_list);
    route.get("/v3/livetv-details", live_tv::show);
    route.get("/livetv-details", live_tv::show);
    route.get("/live-tv/schedules", live_tv::schedules);
    route.get("/v3/live-tv/schedules", live_tv::schedules);
}
