//! Compatibility exports for handlers not yet migrated into domain modules.

pub(crate) use crate::modules::authentication::{
    resolve_authenticated_customer, resolve_customer_viewer,
};
