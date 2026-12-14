<?php
// Fixture for .semgrep/rules/socdis-prefix.yml: functions in a namespace are exempt.

namespace SocialDispatch\Support;

// ok: socdis-prefix-global-function
function helper() {}
