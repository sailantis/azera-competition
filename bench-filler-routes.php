<?php

/**
 * The filler-route mix every benchmark app must declare, defined once.
 *
 * These routes are never dispatched. They exist so each framework matches against a
 * route table of the same size AND the same shapes, because a routing row is only
 * comparable if every entrant was asked to do the same work to find the endpoint that
 * WAS dispatched.
 *
 * Size alone is not enough, which is the mistake this file replaces. For most of this
 * suite's life the six non-Azera apps registered 100 plain static routes while Azera
 * registered a mixture of statics, typed params, nested params and wildcards — so
 * Azera was the only entrant asked to run a dynamic match on this table at all, and it
 * was being compared against frameworks whose fillers were free hash lookups. The
 * Azera generator was also wrong on its own terms: it cycled fixed pools modulo their
 * length, registering every `/blog/<slug>` path twice and stopping at 83 registrations
 * for a request of 100, because each branch counted its own variable rather than the
 * routes it had actually added.
 *
 * Keeping the mix in one file rather than seven copies is what makes it stay
 * consistent: an app that hardcodes its own numbers can drift silently, and
 * `tests/EndpointParityTest` can only assert that each app READS this definition.
 *
 * Shape of each group — every framework spells placeholders differently, but they all
 * express these four:
 *
 *   static        /filler/{n}                                   (70)
 *   typed param   /filler/param/{n}/{id:int}                    (10)
 *   nested params /filler/nested/{n}/{id:int}/posts/{post:int}  (10)
 *   wildcard      /filler/assets/{n}/{file:*}                   (10)
 *
 * Total 100, which is the number every app's home page reports.
 */
return [
    'total'     => 100,
    'statics'   => 70,
    'per_group' => 10,

    /**
     * The three dynamic groups, as a path prefix and the number of placeholders it
     * appends. Each app builds the concrete pattern from these, using its own syntax.
     *
     * @var list<array{segment: string, kind: string}>
     */
    'groups'    => [
        ['segment' => 'param', 'kind' => 'typed'],
        ['segment' => 'nested', 'kind' => 'nested'],
        ['segment' => 'assets', 'kind' => 'wildcard'],
    ],
];
