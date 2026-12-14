//! Compatibility exports for handlers not yet migrated into domain modules.

pub(crate) use crate::modules::authentication::{
    CustomerManagementSession, CustomerViewer, resolve_authenticated_customer,
    resolve_customer_viewer, resolve_device_management_session,
};
