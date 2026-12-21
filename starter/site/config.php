<?php

declare(strict_types=1);

// The Site's host-facing settings. The first host is the canonical origin: put the client's domain
// here. The SMTP password is no setting: `leporello smtp:password` keeps it in storage/.
return [
    'hosts' => ['backstube-moewe.test'],
    'zone' => 'Europe/Berlin',
    'smtp' => [
        'host' => 'smtp.backstube-moewe.test',
        'port' => 587,
        'user' => 'website@backstube-moewe.test',
        'from' => 'website@backstube-moewe.test',
    ],
];
