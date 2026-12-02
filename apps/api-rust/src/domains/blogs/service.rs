use super::{repository,request::Listing};
use crate::{AppState,http::response::ApiError};
use serde_json::{json,Value};
fn localize(mut article: Value, localized: bool) -> Value {
    if localized {
        for field in ["title", "summary", "content", "category", "tags"] {
            let key = format!("{field}_bn");
            let value = &article[key.as_str()];
            if !value.is_null() && value.as_str() != Some("") && !value.as_array().is_some_and(Vec::is_empty) {
                article[field] = value.clone();
            }
        }
    }
    article
}

fn translated_articles(rows: Vec<Value>, translated: bool) -> Vec<Value> {
    rows.into_iter().map(|row| localize(row, translated)).collect()
}

pub async fn show(state:&AppState,key:&str,translated:bool)->Result<Value,ApiError>{
    let (article,related)=repository::article(&state.db,key).await?.ok_or(ApiError::BlogMissing)?;
    Ok(json!({"post":localize(article,translated),"related":translated_articles(related,translated)}))
}
pub async fn index(state:&AppState,filters:&Listing,translated:bool)->Result<Value,ApiError>{
    let (page,per_page)=filters.pagination();
    let offset=(page-1).saturating_mul(per_page);
    let (total,rows)=repository::list(&state.db,filters,offset,per_page).await?;
    let last = total.div_ceil(per_page).max(1);
    let path = format!("{}/api/v3/blogs", state.public_api_origin.trim_end_matches('/'));
    let url = |number| format!("{path}?page={number}");
    let previous = (page > 1).then(|| url(page - 1));
    let next = (page < last).then(|| url(page + 1));
    let start = (!rows.is_empty()).then_some(offset.saturating_add(1));
    let end = (!rows.is_empty()).then_some(offset.saturating_add(rows.len() as u64));
    let mut links = vec![json!({"url": previous, "label": "&laquo; Previous", "page": (page > 1).then_some(page - 1), "active": false})];
    let mut prior = 0;
    for number in (1..=last.min(11))
        .filter(|_| last <= 11)
        .chain((1..=2).filter(|_| last > 11))
        .chain(page.saturating_sub(3).max(3)..=page.saturating_add(3).min(last.saturating_sub(2)))
        .chain(last.saturating_sub(1).max(1)..=last)
    {
        if number <= prior {
            continue;
        }
        if prior != 0 && number > prior + 1 {
            links.push(json!({"url": null, "label": "...", "active": false}));
        }
        links.push(json!({"url": url(number), "label": number.to_string(), "page": number, "active": number == page}));
        prior = number;
    }
    links.push(json!({"url": next, "label": "Next &raquo;", "page": (page < last).then_some(page + 1), "active": false}));
    Ok(json!({
        "current_page": page, "data": translated_articles(rows, translated),
        "first_page_url": url(1), "from": start, "last_page": last, "last_page_url": url(last),
        "links": links, "next_page_url": next, "path": path, "per_page": per_page,
        "prev_page_url": previous, "to": end, "total": total
    }))
}

pub use super::repository::Category;

pub async fn categories(state: &AppState, translated: bool) -> Result<Vec<Category>, ApiError> {
    Ok(repository::categories(&state.db, translated).await?)
}
