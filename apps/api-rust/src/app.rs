use crate::routes;
use laravel::Application;
use laravel::foundation::ApplicationBuilder;

pub fn configure() -> ApplicationBuilder {
    Application::configure().with_routing(|routing, _| {
        routing.api(routes::api::routes).health("/up");
    })
}

pub fn create() -> Application {
    configure().create()
}
