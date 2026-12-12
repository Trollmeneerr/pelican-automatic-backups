<?php

return [
    /*
     * How long to wait for Wings to finish a server backup before giving up, in seconds.
     * Raise this for very large servers or slow disks.
     */
    'wings_backup_timeout' => (int) env('BACKUP_SCHEDULER_WINGS_TIMEOUT', 600),

    /*
     * Optional S3 endpoint to try when a backup host's public endpoint cannot be reached from the
     * panel, e.g. a storage container on the same Docker network ("http://minio:9000").
     * Leave empty to turn the fallback off. A schedule's "Internal endpoint override" always wins.
     */
    'fallback_s3_endpoint' => env('BACKUP_SCHEDULER_FALLBACK_S3_ENDPOINT'),
];
