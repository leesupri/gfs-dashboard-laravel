# docker/secrets

Reserved for credential files that must never be committed (everything here except this
README is git-ignored and excluded from the Docker image by `.dockerignore`).

The current Compose file does **not** need any file here: the containers receive their
credentials from the protected `.env` (see `docs/report-cache.md`, "Docker security").
Keep MySQL root and other administrator passwords in the password manager, not in the
repository.
