<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Assistant Manager Position
    |--------------------------------------------------------------------------
    |
    | The "AM – Assistant Manager" position is offered in the trainee position
    | pickers. Set TRAINING_ASSISTANT_MANAGER_ENABLED=false to hide it again.
    |
    */

    'assistant_manager_enabled' => (bool) env('TRAINING_ASSISTANT_MANAGER_ENABLED', true),

];
