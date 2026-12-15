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

namespace format_smartcards\output\courseformat;

use cm_info;
use completion_info;
use context_course;
use core_courseformat\output\local\content as content_base;
use core_courseformat\output\local\content\section\availability;
use format_smartcards\external\toggle_section;
use format_smartcards\local\appearance;
use format_smartcards\local\appearance_repository;
use format_smartcards\local\appearance_style_resolver;
use format_smartcards\local\card_builder;
use format_smartcards\local\cm_description_resolver;
use format_smartcards\local\section_card_builder;
use format_smartcards\local\section_progress;
use format_smartcards\local\section_progress_resolver;
use format_smartcards\local\text;
use renderer_base;
use section_info;
use stdClass;

/**
 * Main content output class for the SmartCards course format.
 *
 * Builds the grid data structure consumed by the content Mustache template.
 * Every course module becomes a card whose badge is derived only from
 * cm_info availability data (never recomputed).
 *
 * @package    format_smartcards
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class content extends content_base {
    /**
     * Returns the Mustache template used to render the grid.
     *
     * In edit mode the standard core template is used so Moodle's full
     * editing interface (add section, add activity, drag-drop) is available.
     *
     * @param renderer_base $renderer The renderer requesting the template name.
     * @return string Template name.
     */
    public function get_template_name(renderer_base $renderer): string {
        global $PAGE;
        if ($PAGE->user_is_editing()) {
            return parent::get_template_name($renderer);
        }
        return 'format_smartcards/local/content';
    }

    /**
     * Exports all data required by the grid Mustache template.
     *
     * In edit mode delegates entirely to the parent class so the standard
     * Moodle editing controls are rendered correctly.
     *
     * @param renderer_base $output The renderer calling this method.
     * @return stdClass|array Data context for the template.
     */
    public function export_for_template(renderer_base $output): stdClass|array {
        global $PAGE, $USER;

        if ($PAGE->user_is_editing()) {
            return parent::export_for_template($output);
        }

        $format  = $this->format;
        $course  = $format->get_course();
        $modinfo = $format->get_modinfo();
        $context = context_course::instance($course->id);

        $PAGE->requires->js_call_amd('format_smartcards/mutations', 'init');
        $PAGE->requires->js_call_amd('format_smartcards/status_sheet', 'init');

        $canedit = has_capability('moodle/course:manageactivities', $context);

        $formatoptions = $format->get_format_options();
        $appearances   = (new appearance_repository())->get_many_for_activities(array_keys($modinfo->get_cms()));
        $descriptions  = cm_description_resolver::resolve_many($modinfo->get_cms());
        $userid        = (int)$USER->id;

        $navstyle        = $formatoptions['navstyle'] ?? 'default';
        $isaccordion     = $navstyle === 'accordion';
        $istabs          = $navstyle === 'tabs';
        $issectioncards  = $navstyle === 'sectioncards';
        $istrail         = $navstyle === 'trail';
        // Trail is a long single-column scroll, so it always gets the sticky section
        // header too (the sc-sticky wrapper class and its CSS are shared verbatim with
        // navstyle=sticky) — there is no separate 'sticky' + 'trail' combination to
        // offer since navstyle is a single exclusive choice.
        $issticky        = ($navstyle === 'sticky') || $istrail;
        // Whether section 0 (General) participates in the navstyle above instead of
        // always rendering as a plain section outside it (its default, unchanged
        // behaviour when this is off) — see the 'plainsection' field below.
        $includegeneral  = !empty($formatoptions['generalinstyle']);
        $progressdisplay = $formatoptions['progressdisplay'] ?? '';
        // Positive match (show only for a recognised value), not a negative one against
        // 'none' — an unset/empty/unrecognised option value must default to hidden, the
        // same safe-by-default posture 'accordion'/'tabs'/'sticky' above already have.
        $showprogress    = in_array($progressdisplay, ['count', 'percent'], true);

        // Progress is resolved for every section regardless of navstyle or progressdisplay:
        // the accordion/tabs "open the pending section" default (below) needs it even when
        // progressdisplay='none' hides the visible label, so this is never skippable on the
        // strength of the display option alone.
        $completioninfo = new completion_info($course);

        $collapsedids = [];
        $expandedids = [];
        if ($isaccordion) {
            // Loads theme_boost/bootstrap/collapse (as a side effect of its own import
            // chain) to activate Bootstrap's [data-bs-toggle="collapse"] click handling,
            // and persists each manual toggle via format_smartcards_toggle_section, so a
            // student's choice survives reloads.
            $PAGE->requires->js_call_amd('format_smartcards/accordion', 'init');
            $preferences  = $format->get_sections_preferences_by_preference();
            // Cast to int: section_info::$id comes back as a string from the DB, but
            // in_array() below is intentionally strict, so an uncast list here would
            // never match any section id (the exact bug a real course hit).
            $collapsedids = array_map('intval', $preferences[toggle_section::PREFERENCE_COLLAPSED] ?? []);
            $expandedids  = array_map('intval', $preferences[toggle_section::PREFERENCE_EXPANDED] ?? []);
        } else if ($istabs) {
            // No preference to persist: unlike the accordion, a manual tab switch is never
            // expected to survive a reload (confirmed with the user) — every load simply
            // recomputes the same "first pending" default, so activating the native
            // Bootstrap tab machinery is the only setup needed.
            $PAGE->requires->js_call_amd('format_smartcards/tabs', 'init');
        } else if ($issectioncards) {
            // No default-active section either: every card is static until tapped, no
            // "first pending" section to pick for the student ahead of time.
            $modaleffect = $formatoptions['modaleffect'] ?? 'default';
            if (!in_array($modaleffect, ['default', 'zoom', 'flip', 'blur'], true)) {
                $modaleffect = 'default';
            }
            $PAGE->requires->js_call_amd('format_smartcards/section_modal', 'init', [$modaleffect]);
        } else if ($istrail) {
            // Card-level "first pending" default (see trail.js's own docblock) — the
            // section-level equivalent accordion/tabs apply above has no section to open
            // or activate here, since every trail section is always fully expanded.
            $PAGE->requires->js_call_amd('format_smartcards/trail', 'init');
        }

        // Bulk-loaded for every navstyle: besides feeding the section card icon in
        // sectioncards mode, every section heading below resolves its own titlestyle
        // (colour/font) from this same table, regardless of navstyle.
        $sectionappearances = (new appearance_repository())->get_many_for_sections(
            array_map(static fn (section_info $s): int => $s->id, $modinfo->get_section_info_all())
        );

        $sectionsdata = [];
        $untouchedbyindex = [];
        $tabbableindexes = [];
        foreach ($modinfo->get_section_info_all() as $sectioninfo) {
            // Only a section the student truly cannot know about — hidden outright by the
            // teacher, or blocked by a restriction whose own "eye" is closed — is skipped
            // entirely. This is exactly the check every core course format makes
            // (core_courseformat\output\local\base::is_section_visible()): it is already
            // true whenever uservisible is true, and additionally true for a restricted
            // section that is still visible with its condition text showing — that
            // second case is what $sectioninfo->uservisible alone (the previous check
            // here) could never distinguish from "fully hidden", hiding the section from
            // the student instead of showing it greyed out with the restriction reason.
            if ($sectioninfo->section > 0 && !$format->is_section_visible($sectioninfo)) {
                continue;
            }

            // A restricted-but-visible section (see above) still gets a header, but never
            // its own cards or progress: core itself gates the activity list the same way
            // ($showcmlist = $section->uservisible in core_courseformat\output\local\
            // content\section::add_cm_data()), because an individual activity's own
            // cm_info::uservisible has no idea it belongs to a blocked section — leaving
            // the grid/progress alone here would leak content the section itself gates.
            $sectionavailable = $sectioninfo->section === 0 || $sectioninfo->uservisible;

            $cards = $sectionavailable
                ? $this->build_cards_data(
                    $modinfo,
                    $sectioninfo,
                    $course,
                    $output,
                    $appearances,
                    $formatoptions,
                    $userid,
                    $descriptions
                )
                : [];

            // Reuses core's own section availability component wholesale (never
            // recomputed here) — it already produces the right message for a student
            // (short restriction text) versus a teacher previewing it (fuller detail via
            // moodle/course:viewhiddensections), the same bypass cm_info-based badges
            // already rely on elsewhere in this class.
            $availability = new availability($format, $sectioninfo);

            // A section participates in the navstyle's own treatment (collapsible,
            // tabbable, its own card, part of the trail) when it is not section 0, or
            // when it is and $includegeneral opted it in — see this method's docblock.
            $joinsstyle = ($sectioninfo->section > 0 || $includegeneral);

            $iscollapsible = $isaccordion && $joinsstyle;
            // Resolved for every available section that joins the style, regardless of
            // navstyle/progressdisplay — the accordion/tabs default-section logic below
            // needs it even when the label itself stays hidden (see the $completioninfo
            // docblock note above). Never resolved for a restricted section: it would
            // report progress on activities the student cannot see or reach.
            $progress = ($sectionavailable && $joinsstyle)
                ? section_progress_resolver::resolve($completioninfo, $modinfo, $sectioninfo)
                : null;
            $hastracking = $progress !== null && $progress->has_tracking();
            $hasprogress = $hastracking && $showprogress;
            $progresslabel = $hasprogress ? $progress->format_label($progressdisplay) : '';
            // Semantic colour for the progress badge (neutral, or green once nothing is
            // left pending) — the same "fully tracked and complete" condition already
            // computed for the section card's own completion pill below, reused here so
            // the flat/accordion/tabs badge and the sectioncards pill never disagree.
            $progresscomplete = $hastracking && !$progress->has_pending();

            $sectionitem = $sectionappearances[$sectioninfo->id] ?? null;
            $titlestyle = appearance_style_resolver::resolve_section_titlestyle($sectionitem, $formatoptions);

            // Built only for a section that joins the style in sectioncards mode —
            // reuses $cards/$sectionavailable/$hasprogress/$progresslabel computed above
            // rather than recomputing anything, per section_card_builder's own docblock.
            $sectioncard = ($issectioncards && $joinsstyle)
                ? section_card_builder::build(
                    $sectioninfo,
                    $format->get_section_name($sectioninfo),
                    $output,
                    $sectionitem,
                    $appearances,
                    array_column($cards, 'cmid'),
                    $formatoptions,
                    $sectionavailable,
                    !empty($cards),
                    $hasprogress,
                    $progresslabel,
                    $hastracking && $progress->has_pending(),
                    $progresscomplete
                )
                : null;

            // A section is either explicitly collapsed, explicitly expanded, or genuinely
            // untouched (null) — tracking both directions (see toggle_section's docblock)
            // means an explicit expand of a section the accordion had closed by its own
            // default is never confused with a section the student never touched.
            if (!$isaccordion) {
                $explicitopen = null;
            } else if (in_array((int)$sectioninfo->id, $collapsedids, true)) {
                $explicitopen = false;
            } else if (in_array((int)$sectioninfo->id, $expandedids, true)) {
                $explicitopen = true;
            } else {
                $explicitopen = null;
            }

            $sectionsdata[] = [
                'id'               => $sectioninfo->id,
                'num'              => $sectioninfo->section,
                'name'             => text::plain($format->get_section_name($sectioninfo)),
                'issection0'       => ($sectioninfo->section === 0),
                // Renders via the always-plain top block, outside any navstyle: true
                // only for section 0 when it has not opted into the style (the default,
                // unchanged behaviour). Every other section always joins its style.
                'plainsection'     => ($sectioninfo->section === 0 && !$includegeneral),
                'cards'            => $cards,
                'hascards'         => !empty($cards),
                'availability'     => $availability->export_for_template($output),
                'iscollapsible'    => $iscollapsible,
                'isopen'           => $iscollapsible && ($explicitopen ?? false),
                'isactivetab'      => false,
                'hasprogress'      => $hasprogress,
                'progresslabel'    => $progresslabel,
                'progresscomplete' => $progresscomplete,
                'hastitlestyle'    => ($titlestyle !== ''),
                'titlestyle'       => $titlestyle,
                'issectioncard'    => ($sectioncard !== null),
                'sectioncard'      => $sectioncard,
            ];

            $lastindex = array_key_last($sectionsdata);
            if ($sectionavailable && $iscollapsible && $explicitopen === null) {
                $untouchedbyindex[$lastindex] = $progress;
            }
            if ($sectionavailable && $istabs && $joinsstyle) {
                $tabbableindexes[$lastindex] = $progress;
            }
        }

        if ($isaccordion) {
            // Among the sections the student has never touched, let the pending
            // activity pick the one that opens by default — a section already
            // explicitly collapsed or expanded above always keeps that choice.
            $openindex = $this->find_default_active_section_index($untouchedbyindex);
            if ($openindex !== null) {
                $sectionsdata[$openindex]['isopen'] = true;
            }
        } else if ($istabs) {
            // Same "first pending, else first" rule as the accordion (§18 v2.7), just
            // recomputed fresh on every load across every tabbable section — tabs have no
            // per-section preference to respect, so there is no "untouched" subset to
            // narrow down to first.
            $activeindex = $this->find_default_active_section_index($tabbableindexes);
            if ($activeindex !== null) {
                $sectionsdata[$activeindex]['isactivetab'] = true;
            }
        }

        $cardsize = $formatoptions['cardsize'] ?? 'small';
        if (!in_array($cardsize, ['small', 'medium', 'large'], true)) {
            $cardsize = 'small';
        }

        return (object)[
            'uniqid'         => 'sc' . uniqid(),
            'sections'       => $sectionsdata,
            'hassections'    => !empty($sectionsdata),
            'canedit'        => $canedit,
            'editmodeactive' => $PAGE->user_is_editing(),
            'cardsizeclass'  => 'sc-size-' . $cardsize,
            'noframeclass'   => empty($formatoptions['showcardframe']) ? 'sc-noframe' : '',
            'isaccordion'    => $isaccordion,
            'istabs'         => $istabs,
            'issticky'       => $issticky,
            'issectioncards' => $issectioncards,
            'istrail'        => $istrail,
        ];
    }

    /**
     * Picks which section a "pending activity picks the default" navstyle should activate:
     * the first one (in course order) with at least one completion-tracked activity the
     * user has not finished yet, so a returning student lands where they left off. Falls
     * back to the first candidate section when nothing is pending (completion disabled
     * entirely, or everything already complete) rather than leaving nothing active.
     *
     * Shared by two navstyles with different candidate sets: the accordion only considers
     * sections with no explicit collapse/expand preference yet (a manual choice always
     * wins — see toggle_section's docblock); tabs have no such preference to persist (§18
     * v2.18), so every non-section-0 section is always a candidate.
     *
     * @param section_progress[] $candidatesbyindex Progress of candidate sections, keyed
     *                                              by the section's index in
     *                                              $sectionsdata, in course order.
     * @return int|null Index into $sectionsdata to mark active, or null when there were no
     *                   candidate sections at all (e.g. every accordion section already has
     *                   an explicit preference).
     */
    private function find_default_active_section_index(array $candidatesbyindex): ?int {
        $firstindex = null;
        foreach ($candidatesbyindex as $index => $progress) {
            $firstindex ??= $index;
            if ($progress->has_pending()) {
                return $index;
            }
        }
        return $firstindex;
    }

    /**
     * Builds the card data for every visible module in one section.
     *
     * @param \course_modinfo $modinfo Course module info.
     * @param section_info $sectioninfo Section to render.
     * @param stdClass $course Course record.
     * @param renderer_base $output Renderer used to resolve module icon URLs.
     * @param appearance[] $appearances Custom appearance keyed by cmid, from get_many_for_activities().
     * @param array $formatoptions The course's resolved format options.
     * @param int $userid User id to resolve completion state for.
     * @param string[] $descriptions Rendered description HTML keyed by cmid, from
     *                                cm_description_resolver::resolve_many().
     * @return array<int, array<string, mixed>> Card data, one entry per visible module.
     */
    private function build_cards_data(
        \course_modinfo $modinfo,
        section_info $sectioninfo,
        stdClass $course,
        renderer_base $output,
        array $appearances,
        array $formatoptions,
        int $userid,
        array $descriptions
    ): array {
        $cards = [];

        foreach ($this->get_section_cms($modinfo, $sectioninfo) as $cm) {
            $card = card_builder::build(
                $cm,
                $course,
                $output,
                $appearances[$cm->id] ?? null,
                $formatoptions,
                $userid,
                $descriptions[$cm->id] ?? ''
            );
            if ($card !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /**
     * Returns the modules (cm_info objects) belonging to a section in sequence order.
     *
     * @param \course_modinfo $modinfo Course module info.
     * @param section_info $sectioninfo Section info object.
     * @return cm_info[] Ordered array of course modules.
     */
    private function get_section_cms(\course_modinfo $modinfo, section_info $sectioninfo): array {
        $sequence = $sectioninfo->sequence ?? '';
        if (empty($sequence)) {
            return [];
        }

        $cmids  = explode(',', $sequence);
        $result = [];
        foreach ($cmids as $cmid) {
            $cmid = (int)$cmid;
            if ($cmid > 0 && isset($modinfo->cms[$cmid])) {
                $result[] = $modinfo->cms[$cmid];
            }
        }
        return $result;
    }
}
