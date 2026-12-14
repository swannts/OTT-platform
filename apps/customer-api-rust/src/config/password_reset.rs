use laravel::config::Section;

#[derive(Clone, Section)]
pub struct PasswordReset {
    #[env("CUSTOMER_PASSWORD_RESET_BASE_URL")]
    pub base_url: Option<String>,
}
