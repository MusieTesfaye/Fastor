# Coming from FastAPI

The ideas are the same. This is where things are.

| FastAPI | Fastor |
|---|---|
| `@app.get("/items/{id}")` | `$app->get('/items/{id}', ...)` |
| Pydantic model | a class with typed properties |
| `Field(gt=0)`, `Query(max_length=9)` | `#[GreaterThan(0)]`, `#[Max(9)]` |
| `@model_validator` | [`ValidatesItself`](validation.md#several-fields-together) |
| `Body(embed=True)`, `Form()` | `#[Body] string $name` |
| `UploadFile` | [`UploadedFile`](files.md) |
| `Depends(get_user)` | `#[Depends(get_user(...))]` |
| `dependencies=[Depends(...)]` | `dependencies: [...]` |
| `yield` in a dependency | the same |
| `response_model=UserOut` | `response: UserOut::class` |
| `HTTPException(404, "...")` | `abort(404, '...')` |
| `APIRouter` | [`Router`](bigger-apps.md) |
| `BackgroundTasks` | [`BackgroundTasks`](background-tasks.md) |
| `lifespan` | [`$app->onStartup()`, `$app->onShutdown()`](lifecycle.md) |
| `BaseSettings` | [`$app->settings()`](settings.md) |
| `TestClient` | [`TestClient`](testing.md) |
| `app.dependency_overrides` | `$app->override()` |
| `fastapi dev`, `fastapi run` | `fastor dev`, `fastor run` |

## What is different

- **No `async` or `await`.** Ordinary PHP gives way to other requests when it waits.
- **Services need no `Depends`.** A class as a parameter is created, along with what it needs.
- **More is checked at the start.** A dependency that does not exist, or a singleton that uses a
  request, stops the server.
- **JSON types are strict.** `"5"` is not a number in a JSON body. In queries and forms it is.
- **Unknown fields** are ignored, as in Pydantic by default.

## What is not there

OAuth2 scopes per route, ReDoc, leaving out null fields in responses, and mounting other applications.
