<?php

declare(strict_types=1);

namespace {
    // AA_Components pulls include/constants.php, which needs these config.php constants.
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Widget {

    use AA\Widget\SecWidget;
    use AA_Components;
    use AA_Content;
    use AA_Property;
    use PHPUnit\Framework\TestCase;

    /**
     * The input of a secret property of an object. An item field keeps no secret, and its empty input
     * would erase the stored value - so the widget is neither offered for fields nor rendered for them.
     */
    final class SecWidgetTest extends TestCase
    {
        public function test_notOfferedForFields(): void
        {
            self::assertSame(SecWidget::class, AA_Components::getClassNames('AA\\Widget\\Widget')['sec'] ?? null);
            self::assertArrayNotHasKey('sec', AA_Components::getClassArray('AA\\Widget\\Widget'));
        }

        public function test_otherProperty_isRefused(): void
        {
            $this->expectException(\LogicException::class);
            (new SecWidget())->_getRawHtml(new AA_Property('headline', 'Headline', 'text'), new AA_Content());
        }
    }
}
