# Profile photos

Same layout as the Supabase bucket `profile-photos`, stored on the Laravel `public` disk.

    storage/app/public/profile-photos/<user id>/avatar-<ms>.<ext>          avatar, URL kept in profiles.photo
    storage/app/public/profile-photos/<user id>/gallery/<ms>-<rand>.<ext>  gallery (no table, the folder is the list)

Limits: jpg, png, webp, gif. 5 MB each. 10 gallery photos. Change with config keys
`rishtahub.photo_max_kb`, `rishtahub.gallery_max`, `rishtahub.photos_disk` (for example `s3`).

## Endpoints (all need a token, base /api/v1)

| Method | Path | What |
|---|---|---|
| POST | /profile/avatar | multipart field `photo`, replaces the old one, returns `{data:{photo}}` |
| DELETE | /profile/avatar | removes it, profiles.photo = null |
| GET | /profile/gallery | `{data:[{name,url}]}` oldest first |
| POST | /profile/gallery | multipart `photos[]`, up to 10 in total, 201 `{data:[{name,url}]}` |
| DELETE | /profile/gallery/{name} | 204 |
| GET | /profiles/{id}/gallery | other member: only with an accepted interest, else `data: []` |
| DELETE | /admin/profiles/{id}/avatar | admin |
| DELETE | /admin/profiles/{id}/gallery/{name} | admin |

## Frontend (replaces supabase.storage)

    const fd = new FormData(); fd.append("photo", file);          // avatar
    const fd = new FormData(); files.forEach(f => fd.append("photos[]", f));   // gallery
    // do not set Content-Type yourself, the browser adds the boundary

## One time setup

    php artisan storage:link

Old photos from Supabase (run on the machine where the files should end up):

    php artisan rishtahub:import-photos --url=https://XXXX.supabase.co --key=SERVICE_ROLE_KEY --dry-run
    php artisan rishtahub:import-photos --url=https://XXXX.supabase.co --key=SERVICE_ROLE_KEY --base-url=https://api.yoursite.com

Run it on the server after deploy (or copy `storage/app/public/profile-photos` there), so links match the live domain.
