<?php

namespace App\Service\Demo;

/** A payment that would mix demo test money with real money, or let a demo move real money: never carried out. */
class DemoMoneyRefused extends \RuntimeException
{
}
