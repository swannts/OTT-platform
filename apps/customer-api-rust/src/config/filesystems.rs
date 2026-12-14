use laravel::config::filesystems::{Filesystems, LocalDisk};
use laravel::config::{self, Env};

#[config::section]
fn filesystems(env: &Env) -> Filesystems {
    let mut filesystems = Filesystems::from_env(env);
    let public_root = env
        .get::<String>("PUBLIC_STORAGE_PATH")
        .unwrap_or_else(|| "storage/app/public".to_owned());
    let private_root = env
        .get::<String>("PRIVATE_STORAGE_PATH")
        .unwrap_or_else(|| "storage/app/private".to_owned());

    filesystems.add_disk("public", LocalDisk::new(public_root).mount("/storage").public());
    filesystems.add_disk("private", LocalDisk::new(private_root));
    filesystems
}
