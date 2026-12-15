use laravel::prelude::Router;

use super::handlers::{customer_marketing_consent, marketing};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/marketing/featured-collections", marketing::featured_collections);
    route.get("/v3/marketing/campaigns/{slug}", marketing::landing);
    route.get("/me/marketing-consents", customer_marketing_consent::show);
    route.put("/me/marketing-consents", customer_marketing_consent::update);
    route.get(
        "/marketing/unsubscribe/{token}",
        customer_marketing_consent::unsubscribe_prompt,
    );
    route.post(
        "/marketing/unsubscribe/{token}",
        customer_marketing_consent::unsubscribe,
    );
    route.get("/marketing/open/{token}", customer_marketing_consent::track_open);
    route.get("/marketing/click/{token}", customer_marketing_consent::track_click);
}
