use super::{
    contracts::CustomerAuthRepository,
    models::{CustomerManagementSession, CustomerViewer},
};

pub(crate) struct CustomerAuthenticationService<R> {
    repository: R,
}

impl<R: CustomerAuthRepository> CustomerAuthenticationService<R> {
    pub(crate) fn new(repository: R) -> Self {
        Self { repository }
    }

    pub(crate) async fn resolve_customer_viewer(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<CustomerViewer>> {
        let Some(identity) = self
            .repository
            .find_token_identity(authorization)
            .await?
        else {
            return Ok(None);
        };
        if !identity.customer_is_active
            || !has_customer_api_ability(identity.abilities.as_deref())
        {
            return Ok(None);
        }

        // No request-supplied device or profile identifier is trusted here.
        let Some(active_profile_id) = self
            .repository
            .find_device_profile(identity.user_id, identity.token_id)
            .await?
        else {
            return Ok(None);
        };

        Ok(Some(CustomerViewer {
            user_id: identity.user_id,
            sanctum_token_id: identity.token_id,
            active_profile_id,
        }))
    }

    pub(crate) async fn resolve_authenticated_customer(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<i64>> {
        let Some(identity) = self
            .repository
            .find_token_identity(authorization)
            .await?
        else {
            return Ok(None);
        };
        Ok((identity.customer_is_active
            && has_customer_api_ability(identity.abilities.as_deref()))
        .then_some(identity.user_id))
    }

    pub(crate) async fn resolve_device_management_session(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<CustomerManagementSession>> {
        let Some(identity) = self
            .repository
            .find_token_identity(authorization)
            .await?
        else {
            return Ok(None);
        };
        if !identity.customer_is_active {
            return Ok(None);
        }

        Ok(Some(CustomerManagementSession {
            user_id: identity.user_id,
            token_id: identity.token_id,
            token_name: identity.name,
            can_manage_devices: has_device_management_ability(identity.abilities.as_deref()),
        }))
    }
}

fn has_customer_api_ability(abilities: Option<&str>) -> bool {
    abilities
        .and_then(|value| serde_json::from_str::<Vec<String>>(value).ok())
        .is_some_and(|abilities| abilities.iter().any(|ability| ability == "*"))
}

fn has_device_management_ability(abilities: Option<&str>) -> bool {
    abilities
        .and_then(|value| serde_json::from_str::<Vec<String>>(value).ok())
        .is_some_and(|abilities| {
            abilities
                .iter()
                .any(|ability| ability == "*" || ability == "device-sessions:manage")
        })
}

#[cfg(test)]
mod tests {
    use super::{has_customer_api_ability, has_device_management_ability};

    #[test]
    fn general_customer_routes_require_the_unrestricted_sanctum_ability() {
        assert!(has_customer_api_ability(Some(r#"["*"]"#)));
        assert!(!has_customer_api_ability(Some(r#"["device-sessions:manage"]"#)));
        assert!(!has_customer_api_ability(Some(r#"["profile:read"]"#)));
        assert!(!has_customer_api_ability(Some("invalid")));
        assert!(!has_customer_api_ability(None));
    }

    #[test]
    fn device_management_requires_the_exact_scoped_sanctum_ability() {
        assert!(has_device_management_ability(Some(r#"["device-sessions:manage"]"#)));
        assert!(has_device_management_ability(Some(r#"["*"]"#)));
        assert!(!has_device_management_ability(Some(r#"["profile:read"]"#)));
        assert!(!has_device_management_ability(Some("invalid")));
        assert!(!has_device_management_ability(None));
    }

    use super::{CustomerAuthenticationService, CustomerAuthRepository};
    use crate::modules::authentication::contracts::AuthenticatedToken;

    struct DeviceFixture(Option<Option<i64>>);

    impl CustomerAuthRepository for DeviceFixture {
        async fn find_token_identity(
            &self,
            authorization: Option<&str>,
        ) -> laravel::Result<Option<AuthenticatedToken>> {
            assert_eq!(authorization, Some("Bearer fixture"));
            Ok(Some(AuthenticatedToken {
                token_id: 12,
                user_id: 34,
                abilities: Some(r#"["*"]"#.into()),
                name: "fixture".into(),
                customer_is_active: true,
            }))
        }

        async fn find_device_profile(
            &self,
            user_id: i64,
            token_id: i64,
        ) -> laravel::Result<Option<Option<i64>>> {
            assert_eq!((user_id, token_id), (34, 12));
            Ok(self.0)
        }
    }

    #[test]
    fn viewer_requires_a_device_but_allows_an_unselected_profile() {
        let runtime = tokio::runtime::Builder::new_current_thread().build().unwrap();
        runtime.block_on(async {
            for device in [None, Some(None), Some(Some(56))] {
                let service = CustomerAuthenticationService::new(DeviceFixture(device));
                let viewer = service.resolve_customer_viewer(Some("Bearer fixture")).await.unwrap();
                assert_eq!(viewer.map(|v| v.active_profile_id), device);
            }
        });
    }
}
