/**
 * Local ESLint rules that keep the admin app translatable.
 *
 * - digispot-i18n/no-untranslated: user-facing text written as a bare string
 *   (JSX text, text-bearing JSX attributes, string children, createElement
 *   text children, label/title/description-style object properties, and
 *   alert/confirm, notice setters, notify/toUserApiMessage, toast.*, new Error).
 * - digispot-i18n/valid-gettext: __ / _x / _n / _nx from @wordpress/i18n must
 *   take string literals and end with the literal 'digispot-ai' domain; the
 *   build keeps them as wp.i18n.* calls so `wp i18n make-pot` can read them.
 *
 * A deliberate exception: // eslint-disable-next-line digispot-i18n/no-untranslated -- <reason>
 */

const DOMAIN = 'digispot-ai';

// JSX attribute / object property names whose string value is shown to people.
const TEXT_NAME = /^(alt|title|label|placeholder|tooltip|hint|helpText|heading|subtitle|description|message|text|caption|cta|emptyText|aria-(label|description|valuetext|roledescription|placeholder))$|(Label|Text|Title|Message|Description|Heading|Subtitle|Hint|Tooltip|Placeholder|Caption|Cta)$/;

// Keys/attributes whose values are code, data or AI prompt bodies, never UI text.
const NOT_TEXT_NAME = /^(className|class|style|d|points|viewBox|transform|id|key|type|href|src|url|path|to|slug|value|icon|color|variant|tone|format|pattern|regex|method|endpoint|rel|target|role|name|content|prompt|template|system|systemPrompt|\w*(?:Prompt|Template)|instructions?|userInstruction|example|sample|code|query|sql|selector|mime|accept|data-[\w-]+)$/;

// Multi-word prose: starts with a capitalised word and has at least one more word.
const PROSE = /^(?:[^\p{L}\p{N}\s"'`(<#/@$]{1,3}\s*)?[\p{Lu}][\p{L}\p{N}'’.-]*[,:]?\s+\S/u;

// A single token that is an identifier, slug, key or path (never prose).
const ID_LIKE = /^[\w$-]+([./:][\w$-]+)+$|^[a-z0-9]+([_-][a-z0-9]+)*$/;

// setError / setSaveMessage / setNotice / … : state that is rendered as a notice.
const NOTICE_SETTER = /^set\w*(Error|Message|Notice|Success|Warning)$/;

const DEFAULT_ALLOW = [
  'Digispot AI', 'Digispot AI Cloud', 'Google', 'Bing', 'IndexNow', 'llms.txt', 'robots.txt',
  'GA4', 'LCP', 'INP', 'CLS', 'TTFB', 'FCP', 'SEO', 'AI', 'URL', 'XML', 'CSV', 'JSON-LD', 'H1',
  'ms', 'KB', 'MB', 'px',
];

// [text-argument indexes, expected argument count] per gettext function.
const GETTEXT = {
  __: [[0], 2],
  _x: [[0, 1], 3],
  _n: [[0, 1], 4],
  _nx: [[0, 1, 3], 5],
};

const HAS_LETTER = /\p{L}/u;

/** Static text of a string or template literal, or null for anything else. */
function staticText(node) {
  if (!node) return null;
  if (node.type === 'Literal' && typeof node.value === 'string') return node.value;
  if (node.type === 'TemplateLiteral') return node.quasis.map((q) => q.value.cooked ?? '').join(' ');
  return null;
}

/** Whether a piece of text is something a translator should see. */
function isTranslatable(raw, allow) {
  const text = raw.replace(/\s+/g, ' ').trim();
  if (!text || !HAS_LETTER.test(text)) return false;
  if (allow.has(text)) return false;
  if (/^(https?:|\/|#|\.)/.test(text)) return false;
  if (ID_LIKE.test(text)) return false;
  return true;
}

/**
 * Literal leaves of an expression: itself, ternary branches, && / || right-hand
 * sides, both sides of a string `+`, through TS casts.
 */
function textLeaves(node, out = []) {
  if (!node) return out;
  if (node.type === 'TSAsExpression' || node.type === 'TSSatisfiesExpression' || node.type === 'TSNonNullExpression') {
    textLeaves(node.expression, out);
  } else if (node.type === 'BinaryExpression' && node.operator === '+') {
    textLeaves(node.left, out);
    textLeaves(node.right, out);
  } else if (node.type === 'ConditionalExpression') {
    textLeaves(node.consequent, out);
    textLeaves(node.alternate, out);
  } else if (node.type === 'LogicalExpression') {
    textLeaves(node.right, out);
    if (node.operator !== '&&') textLeaves(node.left, out);
  } else if (staticText(node) !== null) {
    out.push(node);
  }
  return out;
}

/** Children of <style>/<script> are CSS or code, never text people read. */
function inCodeElement(node) {
  const parent = node.parent;
  if (!parent || parent.type !== 'JSXElement') return false;
  const name = parent.openingElement.name;
  return name.type === 'JSXIdentifier' && (name.name === 'style' || name.name === 'script');
}

// Calls whose string arguments are never shown as UI text.
const NON_TEXT_CALL = /^(console\.\w+|require|fetch|querySelector\w*|getElementById|addEventListener|removeEventListener|setAttribute|getAttribute|matchMedia|RegExp|test|replace|replaceAll|split|startsWith|endsWith|includes|indexOf|join|localStorage\.\w+|sessionStorage\.\w+|get|has|delete|set|dispatch|select|registerPlugin|registerBlockType|cn|clsx|twMerge|classNames)$/;
const COMPARE = new Set(['===', '!==', '==', '!=', 'in', 'instanceof']);

function isProse(raw) {
  const text = raw.replace(/\s+/g, ' ').trim();
  if (/^[MmLlHhVvCcSsQqTtAaZz]\s?-?[\d.]/.test(text)) return false; // SVG path data
  return PROSE.test(text);
}

/** `flex items-center ${x}`: class lists built in a template. */
function looksLikeCss(node) {
  const words = node.quasis.map((q) => q.value.cooked ?? '').join(' ').trim().split(/\s+/).filter(Boolean);
  if (/(calc|var|rgba?|max|min)\(|\d(px|rem|em)\b|sans-serif/.test(words.join(' '))) return true;
  return words.length > 0 && words.every((w) => /^[a-z0-9:/[\]().%!#_-]+$/.test(w)) && words.some((w) => w.includes('-'));
}

function calleeName(callee) {
  if (callee.type === 'Identifier') return callee.name;
  if (callee.type === 'MemberExpression' && !callee.computed && callee.property.type === 'Identifier') {
    const obj = callee.object.type === 'Identifier' ? callee.object.name + '.' : '';
    return obj + callee.property.name;
  }
  return '';
}

/** Where a string is code, data or already translated rather than UI text. */
function inNonTextContext(node) {
  const p = node.parent;
  if (!p) return true;
  if (p.type === 'ImportDeclaration' || p.type === 'ExportNamedDeclaration' || p.type === 'ExportAllDeclaration' || p.type === 'ImportExpression') return true;
  if (p.type === 'TSLiteralType' || p.type === 'SwitchCase') return true;
  if (p.type === 'Property' && p.key === node) return true;
  if (p.type === 'Property' && NOT_TEXT_NAME.test(keyName(p.key) || '')) return true;
  if (p.type === 'BinaryExpression' && COMPARE.has(p.operator)) return true;
  if (p.type === 'JSXAttribute') {
    const name = p.name.type === 'JSXIdentifier' ? p.name.name : '';
    if (NOT_TEXT_NAME.test(name)) return true;
  }
  if (/^\s*</.test(staticText(node) || '')) return true;
  for (let a = p; a; a = a.parent) {
    if (a.type === 'CallExpression') {
      const name = calleeName(a.callee);
      const last = name.split('.').pop();
      if (GETTEXT[last] || last === 'sprintf' || last === 'interpolate') return true;
      if (NON_TEXT_CALL.test(name) || NON_TEXT_CALL.test(last)) return true;
    }
    if (a.type === 'JSXAttribute') {
      const name = a.name.type === 'JSXIdentifier' ? a.name.name : '';
      if (NOT_TEXT_NAME.test(name)) return true;
    }
    if (a.type.endsWith('Statement') || a.type.endsWith('Declaration') || a.type === 'Program') break;
  }
  return false;
}

function keyName(key) {
  if (!key) return null;
  if (key.type === 'Identifier') return key.name;
  if (key.type === 'Literal' && typeof key.value === 'string') return key.value;
  return null;
}

const noUntranslated = {
  meta: {
    type: 'problem',
    docs: { description: 'Wrap user-facing text in __() from @wordpress/i18n' },
    schema: [{ type: 'object', properties: { allow: { type: 'array', items: { type: 'string' } } }, additionalProperties: false }],
    messages: { untranslated: 'Translate this text: "{{text}}" (wrap it in __(…, \'digispot-ai\')).' },
  },
  create(context) {
    const allow = new Set([...DEFAULT_ALLOW, ...((context.options[0] && context.options[0].allow) || [])]);
    const isTemplateProse = (node) => node.type === 'TemplateLiteral' && node.expressions.length > 0 &&
      node.quasis.some((q) => /\s\p{L}{2,}|\p{L}{2,}\s/u.test(q.value.cooked ?? ''));
    const reported = new WeakSet();
    const check = (node, text) => {
      if (reported.has(node)) return;
      // Markup built as a string (`<span style=…>${x}</span>`) is not text.
      if (/^\s*</.test(text)) return;
      // `${n} left`, `${plan} plan`: a word beside a placeholder is text even
      // when it looks like an id on its own.
      const templateProse = isTemplateProse(node) && !allow.has(text.replace(/\s+/g, ' ').trim());
      if (templateProse || isTranslatable(text, allow)) {
        reported.add(node);
        context.report({ node, messageId: 'untranslated', data: { text: text.replace(/\s+/g, ' ').trim().slice(0, 60) } });
      }
    };
    const checkExpression = (expr) => {
      for (const leaf of textLeaves(expr)) check(leaf, staticText(leaf));
    };

    return {
      JSXText(node) {
        if (inCodeElement(node)) return;
        // Text between tags is always read by people, even a lone lowercase word.
        const text = node.value.replace(/\s+/g, ' ').trim();
        // …and so is "#12 · 3.6k impr", which the path check would skip.
        if ((/^[\p{Ll}]{2,}$/u.test(text) || /^#.*\p{L}{2,}/u.test(text)) && !allow.has(text)) {
          reported.add(node);
          context.report({ node, messageId: 'untranslated', data: { text } });
          return;
        }
        check(node, node.value);
      },
      JSXAttribute(node) {
        const name = node.name.type === 'JSXIdentifier' ? node.name.name : null;
        if (!name || !node.value) return;
        if (!TEXT_NAME.test(name)) {
          // Any other prop that carries a sentence (body, sub, …) is text too.
          if (NOT_TEXT_NAME.test(name)) return;
          const leaves = node.value.type === 'Literal' ? [node.value] : node.value.type === 'JSXExpressionContainer' ? textLeaves(node.value.expression) : [];
          for (const leaf of leaves) {
            const text = staticText(leaf);
            if (text !== null && PROSE.test(text.trim())) check(leaf, text);
          }
          return;
        }
        if (node.value.type === 'Literal') check(node.value, String(node.value.value));
        else if (node.value.type === 'JSXExpressionContainer') checkExpression(node.value.expression);
      },
      JSXExpressionContainer(node) {
        const parent = node.parent;
        if (parent && (parent.type === 'JSXElement' || parent.type === 'JSXFragment') && !inCodeElement(node)) {
          checkExpression(node.expression);
        }
      },
      CallExpression(node) {
        const callee = node.callee;
        const fn = callee.type === 'Identifier' ? callee.name : null;
        const member = callee.type === 'MemberExpression' && !callee.computed && callee.property.type === 'Identifier' ? callee.property.name : null;
        const object = member && callee.object.type === 'Identifier' ? callee.object.name : null;
        const args = node.arguments;

        if (fn === 'createElement' || member === 'createElement') {
          for (const arg of args.slice(2)) {
            if (arg.type === 'ArrayExpression') arg.elements.forEach((el) => el && checkExpression(el));
            else checkExpression(arg);
          }
          return;
        }
        // Text that reaches the screen through a call.
        if (fn === 'alert' || fn === 'confirm' || (object === 'window' && (member === 'alert' || member === 'confirm'))) {
          checkExpression(args[0]);
        } else if ((fn && NOTICE_SETTER.test(fn)) || (member && NOTICE_SETTER.test(member))) {
          checkExpression(args[0]);
        } else if (fn === 'notify' || fn === 'toUserApiMessage' || member === 'notify' || member === 'toUserApiMessage') {
          checkExpression(args[1]);
        } else if (object === 'toast') {
          checkExpression(args[0]);
        } else if (fn === 'sprintf') {
          // Fallbacks passed into a translated sentence (`x || 'Never'`) are text too.
          for (const arg of args.slice(1)) checkExpression(arg);
        }
      },
      // A sentence anywhere else (option lists, validation maps, constants,
      // variables): report it unless it sits somewhere text never goes.
      Literal(node) {
        if (typeof node.value === 'string' && isProse(node.value) && !inNonTextContext(node)) check(node, node.value);
      },
      TemplateLiteral(node) {
        if (node.parent && node.parent.type === 'TaggedTemplateExpression') return;
        const text = staticText(node);
        if ((isProse(text) || isTemplateProse(node)) && !looksLikeCss(node) && !inNonTextContext(node)) check(node, text);
      },
      // Helpers that return a sentence ("Primary categories on 3 pages…").
      ReturnStatement(node) {
        for (const leaf of textLeaves(node.argument)) {
          const text = staticText(leaf);
          if (PROSE.test(text.trim()) || isTemplateProse(leaf)) check(leaf, text);
        }
      },
      ArrowFunctionExpression(node) {
        if (node.body.type === 'BlockStatement') return;
        for (const leaf of textLeaves(node.body)) {
          const text = staticText(leaf);
          if (PROSE.test(text.trim()) || isTemplateProse(leaf)) check(leaf, text);
        }
      },
      NewExpression(node) {
        if (node.callee.type === 'Identifier' && node.callee.name === 'Error') checkExpression(node.arguments[0]);
      },
      Property(node) {
        const key = keyName(node.key);
        if (!key) return;
        const isName = key === 'name';
        if (!isName && !TEXT_NAME.test(key)) {
          // Message maps ({ default: 'Could not load…' }) and other prose values.
          if (NOT_TEXT_NAME.test(key)) return;
          for (const leaf of textLeaves(node.value)) {
            const text = staticText(leaf);
            if (PROSE.test(text.trim())) check(leaf, text);
          }
          return;
        }
        for (const leaf of textLeaves(node.value)) {
          const text = staticText(leaf);
          // `name` is often an id or slug; only prose (has a space) counts there.
          if (isName && !/\s/.test(text.trim())) continue;
          check(leaf, text);
        }
      },
    };
  },
};

const validGettext = {
  meta: {
    type: 'problem',
    docs: { description: 'gettext calls must use literal text and the digispot-ai domain' },
    schema: [],
    messages: {
      literal: '{{fn}}(): argument {{index}} must be a string literal, or translators never see it.',
      domain: "{{fn}}(): the last argument must be the literal '" + DOMAIN + "'.",
      count: '{{fn}}() takes {{count}} arguments.',
    },
  },
  create(context) {
    const local = new Map(); // local name -> gettext function
    return {
      ImportDeclaration(node) {
        if (node.source.value !== '@wordpress/i18n') return;
        for (const spec of node.specifiers) {
          if (spec.type === 'ImportSpecifier' && GETTEXT[spec.imported.name]) local.set(spec.local.name, spec.imported.name);
        }
      },
      CallExpression(node) {
        const callee = node.callee;
        let fn = null;
        if (callee.type === 'Identifier' && local.has(callee.name)) {
          fn = local.get(callee.name);
        } else if (
          // wp.i18n.__(…) written directly (editor code that uses the global).
          callee.type === 'MemberExpression' && !callee.computed && callee.property.type === 'Identifier' &&
          GETTEXT[callee.property.name] &&
          callee.object.type === 'MemberExpression' && !callee.object.computed &&
          callee.object.object.type === 'Identifier' && callee.object.object.name === 'wp' &&
          callee.object.property.type === 'Identifier' && callee.object.property.name === 'i18n'
        ) {
          fn = callee.property.name;
        }
        if (!fn) return;
        const [textArgs, count] = GETTEXT[fn];
        const args = node.arguments;
        if (args.length !== count) {
          context.report({ node, messageId: 'count', data: { fn, count: String(count) } });
          return;
        }
        for (const i of textArgs) {
          const arg = args[i];
          // Plain string literals only: make-pot does not read template literals.
          if (!(arg.type === 'Literal' && typeof arg.value === 'string')) context.report({ node: arg, messageId: 'literal', data: { fn, index: String(i + 1) } });
        }
        const domain = args[count - 1];
        if (!(domain.type === 'Literal' && domain.value === DOMAIN)) context.report({ node: domain, messageId: 'domain', data: { fn } });
      },
    };
  },
};

export default {
  meta: { name: 'eslint-plugin-digispot-i18n' },
  rules: {
    'no-untranslated': noUntranslated,
    'valid-gettext': validGettext,
  },
};
