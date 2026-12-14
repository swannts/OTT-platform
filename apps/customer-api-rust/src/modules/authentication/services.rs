use laravel::prelude::Request;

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
        request: &Request,
    ) -> laravel::Result<Option<CustomerViewer>> {
        let Some(identity) = self
            .repository
            .find_token_identity(request.header("authorization"))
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
        request: &Request,
    ) -> laravel::Result<Option<i64>> {
        let Some(identity) = self
            .repository
            .find_token_identity(request.header("authorization"))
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
        request: &Request,
    ) -> laravel::Result<Option<CustomerManagementSession>> {
        let Some(identity) = self
            .repository
            .find_token_identity(request.header("authorization"))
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
}
