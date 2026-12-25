# API documentation

Fastor describes your API from the code that runs it, so the two cannot disagree. `/docs` shows it, and
`/openapi.json` is for tools: client generators, API gateways, Postman.

They are only there in development. `new App(docs: true)` turns them on in production.

## Try requests in the browser

`/docs` is Swagger UI. Press "Try it out" on a route, fill in the fields and press "Execute". It shows
the answer, and a `curl` command that does the same. Authorize logs in, when the app has a
[security scheme](security.md).

The repository has an example with logins, uploads and validation:

```bash
php Fastor/bin/fastor dev examples/shop.php
```

The app serves everything that the page needs, so it works without internet access.

## Add what code cannot say

```php
use Fastor\Validation\Attributes\Doc;

class Invoice
{
    public function __construct(
        #[Doc('Shown at the top', example: 'ACME Ltd')] public string $company,
        public float $total,
    ) {}
}

/** Sends the invoice by mail. */
$send = fn(int $id) => null;

$app->post('/invoices', fn(Invoice $invoice) => $invoice,
    status: 201,
    summary: 'Create an invoice',
    description: 'The number is assigned when it is sent.',
    tags: ['invoices'],
    responses: [409 => 'There is an invoice for this order'],
    name: 'createInvoice',
);
$app->post('/invoices/{id}/send', $send, tags: ['invoices'], deprecated: true);
```

| Option | In the documentation |
|---|---|
| `summary`, `description` | the texts of the route. Without a description, the first line of the PHPDoc comment is used |
| `tags` | groups |
| `status`, `response` | the successful answer |
| `responses` | others: status and when |
| `name` | the `operationId`, which client generators use as the name of the method |
| `deprecated` | crossed out |
| `options: ['hidden' => true]` | not there at all |

## The document as a whole

```php skip
new App(
    title: 'Shop',
    version: '2.1.0',
    description: 'Orders and invoices',
    openapi: [
        'servers' => [['url' => 'https://api.example.com']],
        'info' => ['contact' => ['email' => 'api@example.com']],
    ],
);
```

`openapi` is merged into the document, so anything in the OpenAPI 3.1 specification can go there.
