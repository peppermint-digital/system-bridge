<?php

namespace Peppermint\SystemBridge\Fehler;

use RuntimeException;

/** Die Meldung ist für Menschen und darf angezeigt werden. `code` = HTTP-Status der Gegenseite, 0 = keine Antwort. */
class VerbindungFehler extends RuntimeException {}
