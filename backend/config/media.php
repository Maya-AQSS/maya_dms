<?php

declare(strict_types=1);

return [

    /*
    | Direcciones que ha tenido antes esta API, separadas por comas (p. ej.
    | "https://dms-api.ejemplo.es"). Los bloques guardan la URL completa de sus
    | imágenes: sin esto, tras cambiar de nombre, las subidas antes del cambio se
    | tratarían como ajenas y saldrían como enlace en la vista previa, el PDF y el DOCX.
    */
    'previous_app_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MEDIA_PREVIOUS_APP_URLS', '')),
    ))),

];
