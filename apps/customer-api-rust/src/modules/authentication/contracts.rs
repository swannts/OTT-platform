/// Persistence boundary needed to resolve a Laravel Sanctum customer session.
pub(crate) trait CustomerAuthRepository {
    async fn find_token_identity(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<AuthenticatedToken>>;

    /// `None` means no matching device; `Some(None)` means a device with no
    /// selected profile.
    async fn find_device_profile(
        &self,
        user_id: i64,
        token_id: i64,
    ) -> laravel::Result<Option<Option<i64>>>;
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) struct AuthenticatedToken {
    pub token_id: i64,
    pub user_id: i64,
    pub abilities: Option<String>,
    pub name: String,
    pub customer_is_active: bool,
}
