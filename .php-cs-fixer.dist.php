<?php
return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules(['encoding' => true, 'full_opening_tag' => true])
    ->setFinder(PhpCsFixer\Finder::create()->in(__DIR__ . '/backend/src')->exclude('Vendor'));
