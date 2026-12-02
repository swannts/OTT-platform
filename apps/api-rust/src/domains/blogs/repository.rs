use super::request::Listing;
use sqlx::{MySql,MySqlPool,QueryBuilder};
use serde::Serialize;
use serde_json::{json,Value};
#[derive(Serialize, sqlx::FromRow)]
pub struct Category {
    category: Option<String>,
    count: i64,
}

pub async fn categories(db:&MySqlPool, translated:bool)->Result<Vec<Category>,sqlx::Error>{
    let column = if translated { "COALESCE(NULLIF(category_bn, ''), category)" } else { "category" };
    let sql = format!("SELECT {column} AS category, COUNT(*) AS count FROM blogs
                       WHERE status = 1 AND deleted_at IS NULL GROUP BY {column} ORDER BY count DESC");
    let rows = sqlx::query_as::<_, Category>(&sql).fetch_all(db).await?;
    Ok(rows)
}
const PUBLISHED: &str = " FROM blogs WHERE status = 1 AND deleted_at IS NULL";
const ARTICLE: &str = "SELECT JSON_OBJECT(
    'id', id, 'title', title, 'title_bn', title_bn, 'slug', slug,
    'summary', summary, 'summary_bn', summary_bn, 'content', content,
    'content_bn', content_bn, 'image_url', image_url, 'category', category,
    'category_bn', category_bn, 'tags', tags, 'tags_bn', tags_bn,
    'author_name', author_name, 'author_avatar', author_avatar,
    'reading_time', reading_time, 'views_count', views_count,
    'is_featured', IF(is_featured, CAST('true' AS JSON), CAST('false' AS JSON)),
    'status', status, 'published_at', DATE_FORMAT(published_at, '%Y-%m-%dT%H:%i:%s.000000Z'),
    'created_at', DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s.000000Z'),
    'updated_at', DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%s.000000Z'),
    'deleted_at', NULL)";

pub async fn article(db:&MySqlPool,key:&str)->Result<Option<(Value,Vec<Value>)>,sqlx::Error>{
    let sql = format!("{ARTICLE}{PUBLISHED} AND (slug = ? OR id = ?) LIMIT 1");
    let Some(mut article) = sqlx::query_scalar::<_,Value>(&sql)
        .bind(key)
        .bind(key.parse::<u64>().ok())
        .fetch_optional(db)
        .await? else { return Ok(None) };

    let id = article["id"].as_u64();
    let result = sqlx::query("UPDATE blogs SET views_count = views_count + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 1 AND deleted_at IS NULL")
        .bind(id)
        .execute(db)
        .await;
    if result.is_ok_and(|result| result.rows_affected() == 1) {
        article["views_count"] = json!(article["views_count"].as_u64().unwrap_or_default().saturating_add(1));
    }

    let sql = format!("{ARTICLE}{PUBLISHED} AND id <> ? AND category = ? ORDER BY published_at DESC LIMIT 3");
    let mut related: Vec<Value> = sqlx::query_scalar(&sql)
        .bind(id)
        .bind(article["category"].as_str())
        .fetch_all(db)
        .await?;
    if related.is_empty() {
        let sql = format!("{ARTICLE}{PUBLISHED} AND id <> ? ORDER BY published_at DESC LIMIT 3");
        related = sqlx::query_scalar(&sql).bind(id).fetch_all(db).await?;
    }

    Ok(Some((article,related)))
}
impl Listing {
    fn filter(&self, query: &mut QueryBuilder<'_, MySql>) {
        query.push(PUBLISHED);
        if let Some(category) = filled(&self.category).filter(|value| !value.eq_ignore_ascii_case("all")) {
            query.push(" AND (category = ").push_bind(category.to_owned())
                .push(" OR category_bn = ").push_bind(category.to_owned()).push(")");
        }
        if self.featured.as_deref().is_some_and(|value| matches!(value.to_ascii_lowercase().as_str(), "1" | "true" | "on" | "yes")) {
            query.push(" AND is_featured = 1");
        }
        if let Some(search) = filled(&self.search) {
            query.push(" AND (");
            let mut terms = query.separated(" OR ");
            for column in ["title", "summary", "title_bn", "summary_bn", "author_name"] {
                terms.push(format!("{column} LIKE ")).push_bind_unseparated(format!("%{search}%"));
            }
            query.push(")");
        }
        if let Some(tag) = filled(&self.tag) {
            query.push(" AND (JSON_CONTAINS(tags, JSON_QUOTE(").push_bind(tag.to_owned())
                .push(")) OR JSON_CONTAINS(tags_bn, JSON_QUOTE(").push_bind(tag.to_owned())
                .push(")) OR tags LIKE ").push_bind(format!("%{tag}%")).push(")");
        }
    }
}

fn filled(value: &Option<String>) -> Option<&str> {
    value.as_deref().map(str::trim).filter(|value| !value.is_empty())
}

pub async fn list(db:&MySqlPool,filters:&Listing,offset:u64,per_page:u64)->Result<(u64,Vec<Value>),sqlx::Error>{
    let mut count_query = QueryBuilder::new("SELECT COUNT(*)");
    filters.filter(&mut count_query);
    let total = count_query.build_query_scalar::<i64>().fetch_one(db).await? as u64;

    let rows = if offset < total {
        let mut data_query = QueryBuilder::new(ARTICLE);
        filters.filter(&mut data_query);
        data_query.push(" ORDER BY published_at DESC, id DESC LIMIT ").push_bind(per_page)
            .push(" OFFSET ").push_bind(offset);
        data_query.build_query_scalar::<Value>().fetch_all(db).await?
    } else {
        Vec::new()
    };

    Ok((total,rows))
}
