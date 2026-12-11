<?php

namespace Peppermint\Verbindungen;

enum Stand: string
{
    case Unbestaetigt = 'unbestaetigt';
    case Aktiv = 'aktiv';
    case Getrennt = 'getrennt';
    case GetrenntVonGegenseite = 'getrennt_von_gegenseite';
}
