<?php

it('sends visitors from / to the home page in their language', function () {
    $this->get('/')->assertRedirect('/en');
    $this->get('/en')->assertOk();
});

it('answers the health check used by deploys', function () {
    $this->get('/up')->assertOk();
});
