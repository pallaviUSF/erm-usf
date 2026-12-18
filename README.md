<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Upload Limits

The admin file manager accepts up to 10 documents, 10 images, and 10 videos in one request, with a maximum of 50 MB per file. Configure the PHP runtime and any reverse proxy/web server to accept up to 30 files and request bodies up to 1536 MB (for example: `upload_max_filesize=50M`, `post_max_size=1536M`, `max_file_uploads=30`, and an appropriate request-body limit such as Nginx `client_max_body_size 1536m`). These settings are deployment-specific and are not changed by Laravel.

## Public File Storage

Folder files use Laravel's local `public` disk (`storage/app/public`). Profile photos use that disk by default for local development and Vercel Blob on Vercel. Connect a **public Vercel Blob** store to the project, enable its `BLOB_READ_WRITE_TOKEN` environment variable, and set `PROFILE_PHOTO_STORAGE=vercel_blob` in Vercel. Profile-photo URLs use the Blob's public URL, which works across serverless instances. Keep the token server-side and never expose it through a `VITE_` variable. Existing local profile photos must be uploaded again after enabling Blob storage.

## Input Validation

Country calling codes are maintained once in `resources/js/constants/countryCodes.js` and shared by the registration, profile, and admin user forms. First and last names, folder names, subfolder names, and file names cannot begin with a digit. Folder and subfolder names are limited to 30 characters; file names are limited to 100 characters. Pincodes accept 5–10 letters and/or digits.

New signups must verify a six-digit email code before a user account is created. Codes expire after 10 minutes, are limited to five attempts, and can be resent once per minute. Configure Laravel's mail transport (`MAIL_*` environment variables) to deliver signup codes.

Email domain validation rejects reserved/example/test domains, known disposable domains (including subdomains), and domains without MX or A/AAAA DNS records. Passing this check confirms the domain can receive mail in principle; signup OTP verification confirms that the user can access that particular email inbox.

## Mobile API

The shared API is versioned under `/api/v1`; the website page routes in `routes/web.php` remain unchanged. Inertia pages use the same-origin session and CSRF cookie, while mobile clients use bearer tokens returned after OTP verification or login (`Authorization: Bearer <token>`). Set `Accept: application/json` for both clients.

- `POST /api/v1/auth/register` — send an OTP; accepts the registration fields and `password_confirmation`.
- `POST /api/v1/auth/register/verify` — verify `email` and six-digit `otp`; returns a bearer token. Optional `device_name` names the token.
- `POST /api/v1/auth/register/resend` — resend an OTP for `email`.
- `POST /api/v1/auth/login` — accepts `email`, `password`, and optional `device_name`; returns a bearer token.
- `GET /api/v1/auth/me` — current user.
- `POST /api/v1/auth/logout` — revoke the current token.

The protected `/api/v1` user, client, folder, file, and todo routes serve both clients. Inertia data requests use the same endpoint URLs; the existing routes in `web.php` are retained as backwards-compatible aliases. Authentication and user/profile API validation uses FormRequests in `app/Http/Requests/Api`. User persistence uses `UserRepository`, and pending mobile registration/account creation uses `ApiRegistrationRepository`. Folder and todo validation/business logic remains in their controllers for now. Run `php artisan migrate` to create Sanctum's `personal_access_tokens` table.

### Chat

The admin and user panels share the `/chat` page and the authenticated `/api/v1/chat` API. Mobile clients should send `Authorization: Bearer <token>` and `Accept: application/json`.

- `GET /api/v1/chat/users?search=...` — find active users available to start a conversation with.
- `GET /api/v1/chat/conversations` — list conversations for the authenticated user.
- `POST /api/v1/chat/conversations` — create or reuse a direct chat with `{"type":"direct","participant_ids":[2]}`; create a group with `{"type":"group","title":"Team","participant_ids":[2,3]}`.
- `GET /api/v1/chat/conversations/{id}/messages` — load the latest 50 messages; pass `after_id` to retrieve newer messages (up to 100 per request).
- `POST /api/v1/chat/conversations/{id}/messages` — send a message with `{"body":"Hello"}` (up to 4,000 characters).
- `PATCH /api/v1/chat/conversations/{id}/messages/{messageId}` — edit your own message with `{"body":"Updated text"}`.
- `DELETE /api/v1/chat/conversations/{id}/messages/{messageId}` — delete your own message for all conversation participants.

Only conversation participants can read or send messages. The web client polls the shared API for new messages; no separate mobile-only chat service is required. Run `php artisan migrate` when deploying to create the chat tables.

## Task Tracking

Task history is grouped into assignment cycles. Each assignment starts a cycle; that assignee's status changes and unassignment are recorded in the same cycle. Unassigning a user preserves their completed timeline, while assigning the task again starts a new cycle. Admins can view the task timeline when the selected user is assigned to it; users see only their own cycles. Run `php artisan migrate` when deploying to add the cycle identifiers and backfill existing task history.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
