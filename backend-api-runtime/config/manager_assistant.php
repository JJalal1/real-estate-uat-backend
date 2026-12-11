<?php

return ['enabled' => filter_var(env('AQER_MANAGER_ASSISTANT_ENABLED', false), FILTER_VALIDATE_BOOLEAN)];
