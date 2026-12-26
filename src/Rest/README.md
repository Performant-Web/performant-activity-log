# src/Rest/: the log over REST

Read only (F18). `Plugin::boot()` calls `EventsController::hook()`, which adds the routes on
`rest_api_init`; no query on a page load. `GET /wp-json/performant-log/v1/events` takes the log's
filters (`search`, `user_id`, `role`, `type`, `action`, `object_type`, `object_id`, `ip`, `after`,
`before`), `page` and `per_page` (1 to 100, default 10), and answers newest first with
`X-WP-Total` and `X-WP-TotalPages`. `GET /events/<id>` answers one event. Each item is
`Export::item()`. Nothing is writable: other methods get core's 404 `rest_no_route`. The
permission is the log's view capability (401 logged out, 403 without it). A read records nothing.

| Class | What it does | Takes and gives | Tests |
| --- | --- | --- | --- |
| `EventsController` | The two read routes, their parameters, schema and errors (400, 404 `perflog_event_not_found`, 503 `perflog_table_missing`). | `hook()`; `get_items()`, `get_item()`: a request in, a response or `WP_Error` out. | `tests/phpunit/EventsControllerTest.php` |
