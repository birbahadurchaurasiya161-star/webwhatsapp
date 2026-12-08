<?php

it('allows the frontend origin with credentials', function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173'])
        ->getJson('/api/v1/health')
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('does not allow unknown origins', function () {
    // एक ही allowed origin हो तो Laravel हमेशा वही भेजता है; browser मिलान न होने पर request रोक देता है।
    // ज़रूरी बात: अनजान site का origin कभी वापस "allowed" न लौटे।
    $response = $this->withHeaders(['Origin' => 'https://evil.example.com'])
        ->getJson('/api/v1/health');

    expect($response->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://evil.example.com')
        ->not->toBe('*');
});
