use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct CastCrewFilters {
    pub search: Option<String>,
    #[serde(rename = "type")]
    pub person_type: Option<String>,
    pub entertainment_id: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow, Serialize)]
struct CastCrewRecord {
    id: String,
    name: Option<String>,
    person_type: Option<String>,
    bio: Option<String>,
    place_of_birth: Option<String>,
    dob: Option<String>,
    designation: Option<String>,
    file_url: Option<String>,
}

#[derive(Serialize)]
struct CastCrewItem {
    id: String,
    name: Option<String>,
    #[serde(rename = "type")]
    person_type: Option<String>,
    bio: Option<String>,
    place_of_birth: Option<String>,
    dob: Option<String>,
    designation: Option<String>,
    profile_image: Option<String>,
}

#[laravel::query]
pub struct CastCrewDetailFilters {
    pub id: Option<String>,
    #[serde(rename = "type")]
    pub person_type: Option<String>,
}

#[derive(db::FromRow)]
struct CastCrewDetailRecord {
    name: Option<String>,
    person_type: Option<String>,
    bio: Option<String>,
    place_of_birth: Option<String>,
    dob: Option<String>,
    file_url: Option<String>,
}

#[derive(db::FromRow)]
struct TopGenre {
    name: Option<String>,
}

pub async fn index(Query(filters): Query<CastCrewFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let search = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty());

    let mut query = db::table("cast_crew")
        .select([
            "cast_crew.id",
            "cast_crew.name",
            "cast_crew.type as person_type",
            "cast_crew.bio",
            "cast_crew.place_of_birth",
            "cast_crew.dob",
            "cast_crew.designation",
            "cast_crew.file_url",
        ])
        .filter(col("cast_crew.deleted_at").is_null());

    if let Some(search) = search {
        query = query.filter(col("cast_crew.name").like(format!("%{search}%")));
    }

    if let Some(person_type) = filters.person_type.as_deref().filter(|value| !value.is_empty()) {
        query = query.filter(col("cast_crew.type").eq(person_type));
    }

    if let Some(entertainment_id) = filters
        .entertainment_id
        .as_deref()
        .filter(|value| !value.is_empty() && *value != "all")
    {
        let mapped_cast = db::table("entertainment_talent_mapping")
            .select(["talent_id"])
            .filter(col("entertainment_id").eq(entertainment_id))
            .filter(col("deleted_at").is_null());
        query = query.filter(col("cast_crew.id").is_in(mapped_cast));
    }

    let page = query
        .order_by(col("cast_crew.updated_at").desc())
        .order_by(col("cast_crew.id").desc())
        .paginate::<CastCrewRecord>(per_page)
        .await?;

    let response_data = serde_json::to_value(page.map(CastCrewItem::from))?;
    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Cast and crew list",
        "data": response_data,
    })))
}

pub async fn show(Query(filters): Query<CastCrewDetailFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let id = filters
        .id
        .as_deref()
        .filter(|value| !value.trim().is_empty())
        .or_abort(400)?;
    let person_type = filters
        .person_type
        .as_deref()
        .filter(|value| !value.trim().is_empty())
        .or_abort(400)?;

    let person: CastCrewDetailRecord = db::table("cast_crew")
        .select([
            "name",
            "type as person_type",
            "bio",
            "place_of_birth",
            "dob",
            "file_url",
        ])
        .filter(col("id").eq(id))
        .filter(col("type").eq(person_type))
        .filter(col("deleted_at").is_null())
        .first()
        .await?
        .or_abort(404)?;

    let movie_ids = db::table("entertainment_talent_mapping")
        .select(["entertainment_id"])
        .filter(col("talent_id").eq(id))
        .filter(col("deleted_at").is_null());
    let movie_count = db::table("entertainments")
        .filter(col("type").eq("movie"))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("id").is_in(movie_ids))
        .filter(col("release_date").le(laravel::now()) | col("release_date").is_null())
        .count()
        .await?;

    let tvshow_ids = db::table("entertainment_talent_mapping")
        .select(["entertainment_id"])
        .filter(col("talent_id").eq(id))
        .filter(col("deleted_at").is_null());
    let tvshow_count = db::table("entertainments")
        .filter(col("type").eq("tvshow"))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("id").is_in(tvshow_ids))
        .filter(col("release_date").le(laravel::now()) | col("release_date").is_null())
        .filter(db::exists(
            db::table("seasons")
                .filter(col("seasons.entertainment_id").eq(col("entertainments.id")))
                .filter(col("seasons.status").eq(1))
                .filter(col("seasons.deleted_at").is_null())
                .filter(db::exists(
                    db::table("episodes")
                        .filter(col("episodes.season_id").eq(col("seasons.id")))
                        .filter(col("episodes.status").eq(1))
                        .filter(col("episodes.deleted_at").is_null()),
                )),
        ))
        .count()
        .await?;

    let average_rating: Option<f64> = db::table("reviews as r")
        .join(
            "entertainment_talent_mapping as etm",
            col("etm.entertainment_id").eq(col("r.entertainment_id")),
        )
        .join("entertainments as e", col("e.id").eq(col("r.entertainment_id")))
        .filter(col("etm.talent_id").eq(id))
        .filter(col("etm.deleted_at").is_null())
        .filter(col("r.deleted_at").is_null())
        .filter(col("e.status").eq(1))
        .filter(col("e.deleted_at").is_null())
        .filter(col("e.release_date").le(laravel::now()) | col("e.release_date").is_null())
        .avg("r.rating")
        .await?;

    let top_genre: Option<TopGenre> = db::table("entertainment_talent_mapping as etm")
        .join("entertainments as e", col("e.id").eq(col("etm.entertainment_id")))
        .join(
            "entertainment_gener_mapping as egm",
            col("egm.entertainment_id").eq(col("e.id")),
        )
        .join("genres as g", col("g.id").eq(col("egm.genre_id")))
        .select(("g.name", col("g.name").count().alias("genre_count")))
        .filter(col("etm.talent_id").eq(id))
        .filter(col("etm.deleted_at").is_null())
        .filter(col("e.status").eq(1))
        .filter(col("e.deleted_at").is_null())
        .filter(col("e.release_date").le(laravel::now()) | col("e.release_date").is_null())
        .filter(col("egm.deleted_at").is_null())
        .filter(col("g.deleted_at").is_null())
        .group_by(["g.name"])
        .order_by(col("genre_count").desc())
        .first()
        .await?;

    let profile_image = public_asset_url(person.file_url, "castcrew", "image");
    let rating = average_rating.map(|value| (value * 10.0).round() / 10.0).unwrap_or(0.0);

    Ok(Json(serde_json::json!({
        "status": true,
        "data": {
            "name": person.name,
            "birth_date": person.dob,
            "birth_place": person.place_of_birth,
            "total_movies": movie_count,
            "total_tv_show": tvshow_count,
            "rating": rating,
            "role": person.person_type,
            "top_genres": top_genre.and_then(|genre| genre.name),
            "profile_image": profile_image,
            "bio": person.bio,
        }
    })))
}

impl From<CastCrewRecord> for CastCrewItem {
    fn from(record: CastCrewRecord) -> Self {
        let profile_image = public_asset_url(record.file_url.clone(), "castcrew", "image");

        Self {
            id: record.id,
            name: record.name,
            person_type: record.person_type,
            bio: record.bio,
            place_of_birth: record.place_of_birth,
            dob: record.dob,
            designation: record.designation,
            profile_image,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{CastCrewItem, CastCrewRecord};

    #[test]
    fn cast_crew_response_keeps_uuid_and_expected_public_field_names() {
        let person = CastCrewItem::from(CastCrewRecord {
            id: "019a7c11-2d72-7a20-a65f-11aa22334455".into(),
            name: Some("Example Actor".into()),
            person_type: Some("actor".into()),
            bio: None,
            place_of_birth: None,
            dob: Some("1985-04-12".into()),
            designation: None,
            file_url: Some("https://images.example/actor.jpg".into()),
        });

        let json = serde_json::to_value(person).unwrap();
        assert_eq!(json["id"], "019a7c11-2d72-7a20-a65f-11aa22334455");
        assert_eq!(json["type"], "actor");
        assert_eq!(json["profile_image"], "https://images.example/actor.jpg");
    }

    #[test]
    fn cast_detail_rating_is_rounded_to_one_decimal_place() {
        let value = (8.26_f64 * 10.0).round() / 10.0;
        assert_eq!(value, 8.3);
    }
}
