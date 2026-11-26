<?php

it('serves the home page', function () {
    $this->get(route('home'))->assertOk();
});
