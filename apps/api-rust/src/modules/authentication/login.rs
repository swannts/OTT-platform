use laravel::http::StatusCode;
use laravel::prelude::*;

use super::{
    requests::{ChangePasswordInput, CheckMobileInput, LoginInput, RegisterInput},
    resolve_customer_viewer,
    resources::{
        change_password_response, error_response, login_response, mobile_exists_response, mobile_required_response,
        register_response, tv_login_response, validation_error_response,
    },
    services::CustomerLoginService,
};

pub async fn check_mobile_exists(request: Request) -> laravel::Result<Response> {
    let input: CheckMobileInput = request.parse()?;
    let Some(mobile) = input.validate() else {
        return Ok(mobile_required_response());
    };
    let exists = CustomerLoginService::default().check_mobile_exists(&mobile).await?;
    Ok(mobile_exists_response(exists))
}

pub async fn change_password(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: ChangePasswordInput = request.parse()?;
    let validated = match input.validate() {
        Ok(validated) => validated,
        Err(error) => return Ok(validation_error_response(error)),
    };
    let outcome = CustomerLoginService::default()
        .change_password(&viewer, validated)
        .await?;
    Ok(change_password_response(outcome))
}

pub async fn register(request: Request) -> laravel::Result<Response> {
    let input: RegisterInput = request.parse()?;
    let validated = match input.validate() {
        Ok(validated) => validated,
        Err(error) => return Ok(validation_error_response(error)),
    };
    let outcome = CustomerLoginService::default().register(validated).await?;
    Ok(register_response(outcome))
}

pub async fn login(request: Request) -> laravel::Result<Response> {
    let input: LoginInput = request.parse()?;
    let validated = match input.validate() {
        Ok(validated) => validated,
        Err(error) => return Ok(validation_error_response(error)),
    };
    let outcome = CustomerLoginService::default().login(validated).await?;
    Ok(login_response(outcome))
}

pub(crate) async fn complete_tv_login(
    user_id: i64,
    session_id: &str,
    device_name: &str,
    platform: &str,
) -> laravel::Result<Response> {
    let outcome = CustomerLoginService::default()
        .complete_tv_login(user_id, session_id, device_name, platform)
        .await?;
    Ok(tv_login_response(outcome))
}
