# Recipe: call other services

curl and `file_get_contents()` work as usual, and the worker continues with other requests meanwhile.

## A small client

```php
class Weather
{
    public function __construct(private string $url) {}

    public function today(string $city): array
    {
        $curl = curl_init("$this->url/today?city=" . rawurlencode($city));
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]);
        $body = curl_exec($curl);
        if ($body === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            abort(502, 'The weather service does not answer');
        }
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}

$app->singleton(Weather::class, fn() => new Weather(env('WEATHER_URL', 'http://127.0.0.1:1')));
$app->get('/weather/{city}', fn(string $city, Weather $weather) => $weather->today($city));
```

```http
GET /weather/Oslo

502
{"error": "The weather service does not answer", "code": 502}
```

It can be a singleton, because it keeps nothing about a request.

!!! warning
    Always set a timeout. Without one, a service that hangs lets your requests pile up until your server
    hangs as well.

## In tests

Replace it, so that tests don't depend on someone else's server:

```php after
class SunnyWeather extends Weather
{
    public function __construct() {}

    public function today(string $city): array
    {
        return ['city' => $city, 'sun' => true];
    }
}

$app->override(Weather::class, fn() => new SunnyWeather());
$client->get('/weather/Oslo')->assertStatus(200)->assertJson(['city' => 'Oslo', 'sun' => true]);
```
