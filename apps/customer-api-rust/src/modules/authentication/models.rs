#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CustomerViewer {
    pub user_id: i64,
    pub sanctum_token_id: i64,
    pub active_profile_id: Option<i64>,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CustomerManagementSession {
    pub user_id: i64,
    pub token_id: i64,
    pub token_name: String,
    pub can_manage_devices: bool,
}
