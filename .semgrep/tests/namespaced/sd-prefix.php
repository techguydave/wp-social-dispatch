<?php
// Fixture for .semgrep/rules/sd-prefix.yml: functions in a namespace are exempt.

namespace SocialDispatch\Support;

// ok: sd-prefix-global-function
function helper() {}
