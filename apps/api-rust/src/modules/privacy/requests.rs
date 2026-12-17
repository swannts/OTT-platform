#[laravel::input]
#[derive(Default)]
pub(crate) struct CreatePrivacyRequestInput {
    pub(crate) request_type: Option<String>,
    pub(crate) customer_note: Option<String>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum PrivacyRequestType {
    AccessExport,
    AccountDeletion,
}

impl PrivacyRequestType {
    pub(crate) fn parse(value: &str) -> Option<Self> {
        match value {
            "access_export" => Some(Self::AccessExport),
            "account_deletion" => Some(Self::AccountDeletion),
            _ => None,
        }
    }

    pub(crate) const fn as_str(self) -> &'static str {
        match self {
            Self::AccessExport => "access_export",
            Self::AccountDeletion => "account_deletion",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub(crate) struct ValidatedPrivacyRequest {
    pub(crate) request_type: PrivacyRequestType,
    pub(crate) customer_note: Option<String>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) struct ValidationError {
    pub(crate) field: &'static str,
    pub(crate) message: &'static str,
}

impl ValidationError {
    pub(crate) const fn new(field: &'static str, message: &'static str) -> Self {
        Self { field, message }
    }
}

impl CreatePrivacyRequestInput {
    pub(crate) fn validate(self) -> Result<ValidatedPrivacyRequest, ValidationError> {
        let Some(raw_type) = self.request_type.as_deref() else {
            return Err(ValidationError::new(
                "request_type",
                "The request type field is required.",
            ));
        };
        let Some(request_type) = PrivacyRequestType::parse(raw_type) else {
            return Err(ValidationError::new(
                "request_type",
                "The selected request type is invalid.",
            ));
        };
        if self
            .customer_note
            .as_ref()
            .is_some_and(|note| note.chars().count() > 2000)
        {
            return Err(ValidationError::new(
                "customer_note",
                "The customer note may not be greater than 2000 characters.",
            ));
        }

        Ok(ValidatedPrivacyRequest {
            request_type,
            customer_note: self.customer_note,
        })
    }
}

pub(crate) fn is_valid_request_id(value: &str) -> bool {
    value.len() == 36
        && value.bytes().enumerate().all(|(index, byte)| match index {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}

#[cfg(test)]
mod tests {
    use super::{CreatePrivacyRequestInput, PrivacyRequestType, ValidationError, is_valid_request_id};

    #[test]
    fn privacy_export_ids_require_a_uuid() {
        assert!(is_valid_request_id("14772480-b7bb-46a7-b8cb-172311fc06b7"));
        assert!(!is_valid_request_id("../../secrets"));
        assert!(!is_valid_request_id("14772480-b7bb-46a7-b8cb"));
    }

    #[test]
    fn validates_supported_privacy_request_types_and_note_length() {
        let access = CreatePrivacyRequestInput {
            request_type: Some("access_export".to_owned()),
            customer_note: Some("Please export my data.".to_owned()),
        }
        .validate()
        .expect("access_export should be valid");
        assert_eq!(access.request_type, PrivacyRequestType::AccessExport);
        assert_eq!(access.request_type.as_str(), "access_export");

        let deletion = CreatePrivacyRequestInput {
            request_type: Some("account_deletion".to_owned()),
            customer_note: None,
        }
        .validate()
        .expect("account_deletion should be valid");
        assert_eq!(deletion.request_type, PrivacyRequestType::AccountDeletion);
        assert_eq!(deletion.request_type.as_str(), "account_deletion");
    }

    #[test]
    fn rejects_missing_or_unsupported_request_type_and_oversized_note() {
        assert_eq!(
            CreatePrivacyRequestInput::default().validate(),
            Err(ValidationError::new(
                "request_type",
                "The request type field is required.",
            ))
        );
        assert_eq!(
            CreatePrivacyRequestInput {
                request_type: Some("rectification".to_owned()),
                customer_note: None,
            }
            .validate(),
            Err(ValidationError::new(
                "request_type",
                "The selected request type is invalid.",
            ))
        );
        assert_eq!(
            CreatePrivacyRequestInput {
                request_type: Some("access_export".to_owned()),
                customer_note: Some("a".repeat(2001)),
            }
            .validate(),
            Err(ValidationError::new(
                "customer_note",
                "The customer note may not be greater than 2000 characters.",
            ))
        );
    }
}
