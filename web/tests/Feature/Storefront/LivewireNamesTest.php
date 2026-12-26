<?php

use Illuminate\Support\Facades\File;

/*
 * Livewire's own script answers to some names itself: a button that calls "watch" reaches $wire.$watch and never the
 * component's method. Every test of that method passes all the same, because tests don't go through the script (P65).
 */
it('gives no component a method whose name Livewire’s script keeps for itself', function () {
    $script = File::get(base_path('vendor/livewire/livewire/dist/livewire.js'));

    expect(preg_match('/var aliases = \{(.*?)\};/s', $script, $list))->toBe(1);
    preg_match_all('/^\s*"?(\w+)"?: "\$\w+"/m', $list[1], $names);
    expect($names[1])->toContain('watch')->toContain('dispatch');

    foreach (File::allFiles(app_path('Livewire')) as $file) {
        $class = new ReflectionClass('App\\Livewire\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()));

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === $class->getName()) {
                expect($names[1])->not->toContain($method->getName());
            }
        }
    }
});
