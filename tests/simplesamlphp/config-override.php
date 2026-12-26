<?php

// The tests have no HTTPS, and a browser only keeps a cookie with SameSite=None over HTTPS.
$config['session.cookie.secure'] = false;
$config['session.cookie.samesite'] = 'Lax';
$config['language.cookie.secure'] = false;
$config['language.cookie.samesite'] = 'Lax';
