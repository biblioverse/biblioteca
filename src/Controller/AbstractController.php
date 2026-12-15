<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController as BaseAbstractController;

/**
 * Base of the app controllers. The dark theme is a CSS class now (templates/ui/bare.html.twig), there are no themed templates anymore.
 */
abstract class AbstractController extends BaseAbstractController
{
}
