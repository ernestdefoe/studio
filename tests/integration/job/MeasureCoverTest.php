<?php

/*
 * This file is part of ernestdefoe/studio.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ErnestDefoe\Studio {
    // For these tests alone (each runs in a process of its own): a name that
    // doesn't exist leads to this machine, and that address counts as public.
    function gethostbynamel(string $host): array|false
    {
        return $host === 'covers.invalid' ? ['127.0.0.1'] : \gethostbynamel($host);
    }

    function filter_var(mixed $value, int $filter = FILTER_DEFAULT, array|int $options = 0): mixed
    {
        return $value === '127.0.0.1' ? $value : \filter_var($value, $filter, $options);
    }
}

namespace ErnestDefoe\Studio\Tests\integration\job {
    use ErnestDefoe\Studio\MeasureCover;
    use ErnestDefoe\Studio\Tests\integration\Listener;
    use ErnestDefoe\Studio\Tests\integration\StudioTestCase;
    use PHPUnit\Framework\Attributes\Test;

    /** Where the request for a cover goes, and how much is taken of it. */
    class MeasureCoverTest extends StudioTestCase
    {
        /** The ratio (height to width, in thousandths) kept for discussion 1 after its cover was asked for. */
        private function measure(string $answer): float
        {
            $listener = new Listener($answer, [8443, 8080]);
            $url = "http://covers.invalid:{$listener->port}/a.png";
            $db = $this->app()->getContainer()->make('db.connection');
            $db->table('discussions')->where('id', 1)->update(['studio_cover' => $url, 'studio_ratio' => 0]);

            (new MeasureCover(1, $url))->handle($db);

            $this->assertTrue($listener->wasReached(), 'The connection goes to the address that was checked');

            return (float) $db->table('discussions')->where('id', 1)->value('studio_ratio');
        }

        private function png(): string
        {
            ob_start();
            imagepng(imagecreatetruecolor(300, 200));

            return (string) ob_get_clean();
        }

        #[Test]
        public function a_cover_is_measured_over_the_address_that_was_checked()
        {
            $this->assertSame(667.0, $this->measure(Listener::answer($this->png())));
        }

        #[Test]
        public function a_large_cover_is_measured_by_its_beginning()
        {
            $this->assertSame(667.0, $this->measure(Listener::answer($this->png().str_repeat('x', 3000000))));
            $this->assertLessThan(60000000, memory_get_peak_usage());
        }

        #[Test]
        public function a_redirect_is_not_followed()
        {
            $this->assertSame(0.0, $this->measure(Listener::answer($this->png(), '302 Found', "Location: http://127.0.0.1/\r\n")));
        }

        #[Test]
        public function a_proxy_from_the_environment_is_not_used()
        {
            putenv('http_proxy=http://127.0.0.1:9');
            $this->assertSame(667.0, $this->measure(Listener::answer($this->png())));
        }

        #[Test]
        public function only_public_addresses_are_asked()
        {
            $this->assertSame('1.1.1.1', MeasureCover::publicAddress('1.1.1.1'));
            $this->assertSame('2606:4700::1111', MeasureCover::publicAddress('[2606:4700::1111]'));

            foreach (['example.com.', '10.0.0.1', '100.64.0.1', '168.63.129.16', '169.254.169.254', '192.0.2.1', '224.0.0.1', '[::1]', '[::ffff:8.8.8.8]', '[64:ff9b::7f00:1]', '[2001::1]', '[2002:7f00:1::]', '[3fff::1]', '[5f00::1]', '[fc00::1]', '[fec0::1]', '[ff02::1]'] as $host) {
                $this->assertNull(MeasureCover::publicAddress($host), $host);
            }
        }
    }
}
