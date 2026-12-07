<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Tests that every progress bar of the templates gets its width from the stylesheet.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud;

use basic_testcase;

/**
 * A bar only passes its percentage as the --ph-progress custom property: without a rule doing
 * width: var(--ph-progress) for its classes it is drawn with no width at all, and nothing in the
 * rendered HTML shows it. The two report bars stayed empty that way from April to December 2026.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class template_progress_test extends basic_testcase {
    /** @var string[] Body and block classes that only scope a selector and say nothing about the bar. */
    private const SCOPE_CLASSES = ['block_playerhud', 'path-blocks-playerhud', 'filter_playerhud', 'path-user'];

    /**
     * Class names of an attribute value, without the Mustache tags written inside it.
     *
     * @param string $value Raw value of a class attribute.
     * @return string[] Class names.
     */
    private function class_names(string $value): array {
        $plain = preg_replace('/\{\{[^}]*\}\}/', ' ', $value);
        return preg_split('/\s+/', trim($plain), -1, PREG_SPLIT_NO_EMPTY);
    }

    /**
     * Class names of the class attribute of an opening tag.
     *
     * @param string $tag The opening tag.
     * @return string[] Class names, empty when the tag has none.
     */
    private function tag_classes(string $tag): array {
        return preg_match('/\sclass="([^"]*)"/', $tag, $match) ? $this->class_names($match[1]) : [];
    }

    /**
     * The selectors of styles.css whose rule sets the width from --ph-progress, each one reduced to
     * the classes it asks of the bar and of the element just above it.
     *
     * @return array List of [string[] bar classes, string[] parent classes].
     */
    private function width_selectors(): array {
        global $CFG;

        $css = file_get_contents($CFG->dirroot . '/blocks/playerhud/styles.css');
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

        $selectors = [];
        foreach ($rules as [, $selectorlist, $body]) {
            if (!preg_match('/(^|[;\s])width\s*:\s*var\(\s*--ph-progress\b/', $body)) {
                continue;
            }
            foreach (explode(',', $selectorlist) as $selector) {
                $compounds = [];
                foreach (preg_split('/\s+/', trim($selector), -1, PREG_SPLIT_NO_EMPTY) as $compound) {
                    preg_match_all('/\.([a-zA-Z0-9_-]+)/', $compound, $names);
                    $classes = array_values(array_diff($names[1], self::SCOPE_CLASSES));
                    if ($classes) {
                        $compounds[] = $classes;
                    }
                }
                if ($compounds) {
                    $bar = array_pop($compounds);
                    $selectors[] = [$bar, $compounds ? array_pop($compounds) : []];
                }
            }
        }
        return $selectors;
    }

    /**
     * Every element that passes --ph-progress is matched, with its parent, by a selector of a rule
     * that turns the property into a width.
     */
    public function test_every_progress_bar_has_a_width_rule(): void {
        global $CFG;

        $selectors = $this->width_selectors();
        $this->assertNotEmpty($selectors, 'styles.css must keep the rules that size the bars.');

        $bars = 0;
        $unstyled = [];
        foreach (glob($CFG->dirroot . '/blocks/playerhud/templates/*.mustache') as $file) {
            $template = file_get_contents($file);
            preg_match_all('/<[a-z][a-z0-9]*\b[^>]*--ph-progress\s*:[^>]*>/is', $template, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$tag, $offset]) {
                $bars++;
                // The bar sits directly inside its .progress container: the last opening tag before it.
                preg_match_all('/<[a-z][a-z0-9]*\b[^>]*>/is', substr($template, 0, $offset), $before);
                $parenttag = end($before[0]) ?: '';
                $barclasses = $this->tag_classes($tag);
                $parentclasses = $this->tag_classes($parenttag);

                $covered = false;
                foreach ($selectors as [$wantbar, $wantparent]) {
                    if (!array_diff($wantbar, $barclasses) && !array_diff($wantparent, $parentclasses)) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) {
                    $line = substr_count(substr($template, 0, $offset), "\n") + 1;
                    $unstyled[] = basename($file) . ':' . $line;
                }
            }
        }

        $this->assertGreaterThan(0, $bars, 'The templates must still have progress bars to check.');
        $this->assertSame([], $unstyled, 'These bars pass --ph-progress but no rule in styles.css sizes them.');
    }
}
