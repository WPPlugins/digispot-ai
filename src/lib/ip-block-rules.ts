/**
 * The IP block list as server / CDN rules, for pages a page-cache plugin serves
 * before WordPress (and the block-list check) ever runs. Pure: tested by
 * tests/js/ip-block-rules.test.mjs.
 */

export type BlockRuleFormat = 'cloudflare' | 'htaccess' | 'nginx'

/** Rules blocking every value (IP or CIDR range), in one format. '' for an empty list. */
export function blockRules(values: string[], format: BlockRuleFormat): string {
  const list = Array.from(new Set(values.map((v) => v.trim()).filter(Boolean)))
  if (!list.length) return ''
  switch (format) {
    case 'cloudflare':
      // Expression for a WAF custom rule with the action "Block".
      // eslint-disable-next-line digispot-i18n/no-untranslated -- server rule syntax, not prose
      return `(ip.src in {${list.join(' ')}})`
    case 'htaccess':
      // Apache 2.4 authorization; keeps everyone else allowed.
      // eslint-disable-next-line digispot-i18n/no-untranslated -- server rule syntax, not prose
      return ['<RequireAll>', '  Require all granted', ...list.map((v) => `  Require not ip ${v}`), '</RequireAll>'].join('\n')
    case 'nginx':
      // eslint-disable-next-line digispot-i18n/no-untranslated -- server rule syntax, not prose
      return list.map((v) => `deny ${v};`).join('\n')
  }
}
