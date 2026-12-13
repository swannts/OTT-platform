use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

#[derive(db::FromRow)]
struct FaqRecord {
    id: Option<String>,
    question: Option<String>,
    question_bn: Option<String>,
    answer: Option<String>,
    answer_bn: Option<String>,
}

#[derive(Serialize)]
struct FaqItem {
    id: Option<String>,
    question: Option<String>,
    answer: Option<String>,
}

pub async fn index(request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let locale = request
        .header("app-locale")
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .to_ascii_lowercase();
    let use_bangla = locale.starts_with("bn");

    let records: Vec<FaqRecord> = db::table("faqs")
        .select(["public_id as id", "question", "question_bn", "answer", "answer_bn"])
        .filter(col("status").eq(true))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .limit(100)
        .get()
        .await?;

    let data: Vec<FaqItem> = records
        .into_iter()
        .map(|faq| {
            let question = localized(faq.question, faq.question_bn, use_bangla);
            let answer = localized(faq.answer, faq.answer_bn, use_bangla).map(|html| ammonia::clean(&html));
            FaqItem {
                id: faq.id,
                question,
                answer,
            }
        })
        .collect();

    Ok(Json(serde_json::json!({ "status": true, "data": data })))
}

fn localized(english: Option<String>, bangla: Option<String>, use_bangla: bool) -> Option<String> {
    if use_bangla {
        bangla.filter(|value| !value.trim().is_empty()).or(english)
    } else {
        english
    }
}

#[cfg(test)]
mod tests {
    use super::localized;

    #[test]
    fn faq_localization_falls_back_to_english_when_bangla_is_empty() {
        assert_eq!(
            localized(Some("Question".into()), Some("  ".into()), true),
            Some("Question".into())
        );
    }

    #[test]
    fn faq_answer_html_is_sanitized() {
        assert_eq!(ammonia::clean("<p>Help</p><script>alert(1)</script>"), "<p>Help</p>");
    }
}
