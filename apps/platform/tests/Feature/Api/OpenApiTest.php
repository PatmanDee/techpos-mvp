<?php

/*
| Spec 9.1: the OpenAPI 3.1 document is generated from the code, so the API
| is defined in one place. Typed clients are generated from this document.
*/

it('exports an OpenAPI 3.1 document covering /api/v1', function () {
    $path = storage_path('framework/testing/openapi-test.json');

    $this->artisan('scramble:export', ['--path' => $path])->assertSuccessful();

    $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    unlink($path);

    expect($document['openapi'])->toStartWith('3.1')
        ->and($document['paths'])->toHaveKey('/health');
});
