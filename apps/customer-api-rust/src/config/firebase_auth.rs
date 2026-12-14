use laravel::config::Section;

#[derive(Clone, Section)]
pub struct FirebaseAuth {
    #[env("FIREBASE_WEB_API_KEY")]
    pub web_api_key: Option<String>,
}
