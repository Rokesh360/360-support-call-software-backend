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

## Admin API and Exotel

Set the admin credentials in `.env` (use a strong, unique password), then run the migrations and seed the admin:

```dotenv
ADMIN_NAME=Administrator
ADMIN_EMAIL=admin@example.com
ADMIN_PASSWORD="use-a-strong-unique-password"
```

```sh
php artisan migrate
php artisan db:seed
```

Configure these values in `.env` before connecting Exotel:

```dotenv
EXOTEL_SID=your_account_sid
EXOTEL_API_KEY=your_api_key
EXOTEL_API_TOKEN=your_api_token
EXOTEL_SUBDOMAIN=api.in.exotel.com
EXOTEL_CALLER_ID=your_exophone
EXOTEL_WEBHOOK_SECRET=a-long-random-secret
```

Exotel callbacks are mapped to the software call fields as follows:

- `CallSid`/`Sid` -> `call_sid`
- `Direction`/`CallDirection` -> `direction` (`inbound` or `outbound`)
- inbound `From`/`CallFrom` -> `customer_number`; inbound `To`/`CallTo` -> `agent_number`
- outbound `To`/`CallTo` -> `customer_number`; outbound `From`/`CallFrom` -> `agent_number`
- `Status`/`CallStatus` -> normalized `status`
- `ConversationDuration`/`Duration`/`CallDuration` -> `duration` in seconds
- `RecordingUrl`/`RecordUrl` -> `recording_url`
- `StartTime`/`StartTimeUTC`/`DateCreated` -> `started_at`
- `EndTime`/`EndTimeUTC` -> `ended_at`
- `CustomField` -> local call ID lookup; the complete callback is retained in `raw_payload`

Each Exotel SID maps to one parent call record. Distinct status events are retained in `call_logs`; retrying the same SID, event type, and status updates the existing log entry instead of creating duplicates.

The admin API issues a 12-hour bearer token from `POST /api/login` with an admin user's email and password. Send it as `Authorization: Bearer <token>` for protected endpoints. `POST /api/logout` revokes the token.

Admins can create employee accounts with `POST /api/employees`, providing `name`, `email`, `phone`, and `password`. Creation also posts the employee to Exotel's `POST /v2/accounts/{SID}/users` endpoint with the `user` role. It uses the configured Exotel API key/token with Basic Auth. The response includes the Exotel sync timestamp; if Exotel provisioning fails, the local employee is retained and `POST /api/employees/{id}/exotel-sync` retries it. Employees can be listed with `GET /api/employees`.

Employees sign in at `POST /api/employee/login`; their token only grants access to their own calls through `GET /api/employee/calls`, `GET /api/employee/calls/failed`, call detail, and recording endpoints under `/api/employee/calls`. Call ownership is matched by employee ID or the employee phone number recorded by Exotel.

Call and diversion persistence is handled by `app/Repositories`, and API input validation is defined in `app/Http/Requests`. Exotel HTTP communication remains in `app/Services/ExotelService.php`.

### Call and client-query completion flow

The Exotel `status` field tracks telephony state (for example `queued`, `in-progress`, or `completed`). The separate `query_status` field tracks resolution of the client's query and starts as `pending`; the webhook and Exotel sync update only call details, not query resolution.

- An employee calls the client. Exotel sends the status webhook, or an admin can refresh the call with `POST /api/calls/{id}/sync`. When Exotel reports the call as completed, `status` becomes `completed`.
- The employee can then send `PATCH /api/employee/calls/{id}` with their bearer token and `{"query_status":"completed"}`. This is limited to that employee's calls and returns HTTP 422 if the call itself is not completed.
- Admins can view the call/query statuses in `GET /api/calls`, filter with `query_status=pending` or `query_status=completed`, and update query status with `PATCH /api/calls/{id}`. Admins can also update notes and disposition through that endpoint.
- Employees can view their own query status in `GET /api/employee/calls` and filter with the same `query_status` parameter.

Protected endpoints:

- `GET /api/calls` — imports all calls returned by Exotel's cursor-paginated call-list API, then returns paginated records; supports `status` (including `in-progress`), `direction` (`inbound` or `outbound`), and `search` filters. Each call includes its `agent` employee (resolved by ID or normalized agent phone), `agent_name`, and matched `contact` (plus the legacy `customer_name` field). The `exotel` response field reports Exotel's total, fetched/synced counts, and sync status. If Exotel is unavailable, the endpoint still returns locally stored calls and reports the failure in `exotel.error`.
- `GET /api/calls/failed` — imports Exotel calls, then returns failed, busy, no-answer, and canceled records with the same `exotel` sync status.
- `POST /api/calls` — start an Exotel click-to-call.
- `GET /api/calls/{id}` and `GET /api/calls/{id}/recording` — record and recording URL access.
- `PATCH /api/calls/{id}` and `POST /api/calls/{id}/sync` — update notes/disposition/query status or refresh call status.
- `PATCH /api/employee/calls/{id}` — after the Exotel call completes, let the owning employee mark the client query completed and save notes/disposition.
- `GET /api/employee/escalation-options` — list employees available for call escalation.
- `GET /api/call-diversion` and `PUT /api/call-diversion` — view and set the inbound diversion destination.

Configure Exotel to send status callbacks to `/api/webhooks/exotel/status` and use the same webhook secret. Outgoing calls subscribe to both answered and terminal events so active calls update to `in-progress`. Configure the same callback in the inbound Exotel call flow to receive inbound active-call updates. Incoming numbers should also be routed to the configured destination in that flow; the diversion endpoint stores and administers the destination but does not configure Exotel's flow.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
