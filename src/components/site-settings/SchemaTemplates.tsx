import { useEffect, useState } from "react"
import { ArrowDown, ArrowUp, Plus, Trash2, Layers } from "lucide-react"
import { __, _n, sprintf } from "@wordpress/i18n"
import { Button } from "../ui/button"
import { AppNotice } from "../ui/app-notice"
import { AppSelect } from "../ui/app-select"
import { VideoSchemaSetting } from "./VideoSchemaSetting"
import {
  getSchemaTemplates,
  getSchemaTypes,
  saveSchemaTemplates,
  type SchemaConditionKind,
  type SchemaTemplate,
  type SchemaTemplateChoices,
  type SchemaTemplateCondition,
  type SchemaTemplateMatches,
  type SchemaTypeDef,
} from "../../api/schemaApi"

const KIND_LABELS: Record<SchemaConditionKind, string> = {
  post_type: __("Post type is", "digispot-ai"),
  category: __("In category", "digispot-ai"),
  tag: __("Has tag", "digispot-ai"),
  post_ids: __("Post ID is one of", "digispot-ai"),
  url: __("URL path matches", "digispot-ai"),
  front_page: __("Is the front page", "digispot-ai"),
}

const GROUP_LABELS: Record<string, string> = {
  content: __("Content", "digispot-ai"),
  page: __("Page", "digispot-ai"),
  rich: __("Rich results", "digispot-ai"),
  business: __("Business", "digispot-ai"),
  commerce: __("Products & reviews", "digispot-ai"),
}

const inputClass =
  "h-9 w-full rounded-md border border-gray-300 bg-white px-2 text-xs text-gray-900 focus:outline-none focus:ring-2 focus:ring-brand-300"

/** Server may send `fields: []` for an empty object (PHP). */
function asObject(v: unknown): Record<string, unknown> {
  return v && typeof v === "object" && !Array.isArray(v) ? (v as Record<string, unknown>) : {}
}

function newRule(n: number): SchemaTemplate {
  return {
    id: `new-${Date.now().toString(36)}-${n}`,
    name: "",
    type: "Article",
    match: "all",
    conditions: [{ kind: "post_type", value: "post" }],
    fields: {},
  }
}

/**
 * Schema templates: apply a schema type (and default field values) to every
 * page matching conditions. Stored by Digispot_Schema_Templates; a page's own
 * schema type always wins, and the first matching template applies.
 */
export function SchemaTemplates() {
  const [rules, setRules] = useState<SchemaTemplate[]>([])
  const [types, setTypes] = useState<SchemaTypeDef[]>([])
  const [choices, setChoices] = useState<SchemaTemplateChoices>({ post_types: [], categories: [], tags: [] })
  const [matches, setMatches] = useState<SchemaTemplateMatches | null>(null)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [dirty, setDirty] = useState(false)
  const [notice, setNotice] = useState<{ variant: "success" | "error"; message: string } | null>(null)

  useEffect(() => {
    Promise.all([getSchemaTemplates(), getSchemaTypes()])
      .then(([t, s]) => {
        setRules(t.rules.map((r) => ({ ...r, fields: asObject(r.fields) })))
        setMatches(t.matches ?? null)
        setChoices(t.choices)
        setTypes(s.types)
      })
      .catch((e: Error) => setNotice({ variant: "error", message: e.message }))
      .finally(() => setLoading(false))
  }, [])

  const update = (i: number, patch: Partial<SchemaTemplate>) => {
    setRules((prev) => prev.map((r, j) => (j === i ? { ...r, ...patch } : r)))
    setDirty(true)
  }
  const move = (i: number, d: number) => {
    setRules((prev) => {
      const next = prev.slice()
      const [row] = next.splice(i, 1)
      next.splice(i + d, 0, row)
      return next
    })
    setDirty(true)
  }
  const setCondition = (i: number, c: number, patch: Partial<SchemaTemplateCondition>) =>
    update(i, { conditions: rules[i].conditions.map((cond, k) => (k === c ? { ...cond, ...patch } : cond)) })

  const save = async () => {
    setSaving(true)
    setNotice(null)
    try {
      const res = await saveSchemaTemplates(rules)
      setRules(res.rules.map((r) => ({ ...r, fields: asObject(r.fields) })))
      setMatches(res.matches)
      setDirty(false)
      setNotice({ variant: "success", message: __("Schema templates saved. Pages pick them up on their next view.", "digispot-ai") })
    } catch (e) {
      setNotice({ variant: "error", message: (e as Error).message })
    } finally {
      setSaving(false)
    }
  }

  const grouped: Record<string, SchemaTypeDef[]> = {}
  types.forEach((t) => {
    ;(grouped[t.group] = grouped[t.group] || []).push(t)
  })

  const valueInput = (i: number, c: number, cond: SchemaTemplateCondition) => {
    const list =
      cond.kind === "post_type" ? choices.post_types : cond.kind === "category" ? choices.categories : cond.kind === "tag" ? choices.tags : null
    if (cond.kind === "front_page") {
      return <span className="text-2xs text-gray-500">{__("No value needed", "digispot-ai")}</span>
    }
    if (list) {
      return (
        <AppSelect
          size="sm"
          className="min-w-0 flex-1"
          value={String(cond.value)}
          onChange={(v) => setCondition(i, c, { value: v })}
          options={[
            { value: "", label: __("— Choose —", "digispot-ai") },
            ...list.map((o) => ({ value: o.value, label: o.label })),
          ]}
        />
      )
    }
    const text = Array.isArray(cond.value) ? cond.value.join(", ") : String(cond.value ?? "")
    return (
      <input
        className={`${inputClass} flex-1`}
        value={text}
        placeholder={cond.kind === "url" ? "/services/*" : "12, 45, 78"}
        onChange={(e) => setCondition(i, c, { value: e.target.value })}
      />
    )
  }

  /** Default values for a template's scalar fields (repeaters/lists are page-specific). */
  const fieldDefaults = (i: number, rule: SchemaTemplate) => {
    const def = types.find((t) => t.type === rule.type)
    const scalars = (def?.fields ?? []).filter((f) => f.type !== "repeater" && f.type !== "list")
    if (!scalars.length) return null
    return (
      <details className="rounded-lg border border-gray-100 bg-gray-50/60 p-3">
        <summary className="cursor-pointer text-2xs font-semibold text-gray-700">
          {__("Default field values (optional)", "digispot-ai")}
        </summary>
        <p className="mt-1 text-3xs text-gray-500">
          {__("Used when a page leaves the field empty. Leave blank to fill from each page (title, dates, image).", "digispot-ai")}
        </p>
        <div className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
          {scalars.map((f) => (
            <label key={f.key} className="block text-2xs text-gray-700">
              {f.label}
              {f.type === "select" ? (
                <AppSelect
                  size="sm"
                  className="mt-1"
                  aria-label={f.label}
                  value={String(rule.fields[f.key] ?? "")}
                  onChange={(v) => update(i, { fields: { ...rule.fields, [f.key]: v } })}
                  options={[
                    { value: "", label: __("— Not set —", "digispot-ai") },
                    ...(f.options ?? []).map((o) => ({ value: o, label: o })),
                  ]}
                />
              ) : (
                <input
                  className={`${inputClass} mt-1`}
                  type={f.type === "number" ? "number" : f.type === "date" ? "date" : "text"}
                  value={String(rule.fields[f.key] ?? "")}
                  onChange={(e) => update(i, { fields: { ...rule.fields, [f.key]: e.target.value } })}
                />
              )}
            </label>
          ))}
        </div>
      </details>
    )
  }

  if (loading) {
    return <div className="py-16 text-center text-xs text-gray-500">{__("Loading schema templates…", "digispot-ai")}</div>
  }

  return (
    <div className="space-y-4">
      <div>
        <h2 className="flex items-center gap-2 text-sm font-bold text-gray-900">
          <Layers className="h-4 w-4 text-brand-600" />
          {__("Schema templates", "digispot-ai")}
        </h2>
        <p className="mt-1 text-xs leading-relaxed text-gray-600">
          {__(
            "Give whole groups of pages the right schema type in one place — for example every post in “Recipes” as Recipe, or every page under /services/ as Service. The first matching template wins; a type chosen on the page itself always wins over templates.",
            "digispot-ai",
          )}
        </p>
      </div>

      {notice && <AppNotice variant={notice.variant} message={notice.message} onDismiss={() => setNotice(null)} />}

      <VideoSchemaSetting />

      {rules.length === 0 && (
        <div className="rounded-xl border border-dashed border-gray-300 p-6 text-center text-xs text-gray-500">
          {__("No templates yet. Posts use Article and pages use WebPage (or About/Contact page by their address) until you add one.", "digispot-ai")}
        </div>
      )}

      {rules.map((rule, i) => {
        const count = matches?.counts[rule.id]
        return (
          <div key={rule.id} className="space-y-3 rounded-xl border border-gray-200 bg-white p-4 shadow-xs">
            <div className="flex flex-wrap items-center gap-2">
              <span className="rounded bg-gray-100 px-1.5 py-0.5 text-3xs font-bold text-gray-600">#{i + 1}</span>
              <input
                className={`${inputClass} max-w-xs flex-1`}
                value={rule.name}
                placeholder={__("Template name (e.g. Recipes)", "digispot-ai")}
                aria-label={__("Template name", "digispot-ai")}
                onChange={(e) => update(i, { name: e.target.value })}
              />
              <AppSelect
                size="sm"
                className="w-auto min-w-[10rem]"
                value={rule.type}
                aria-label={__("Schema type", "digispot-ai")}
                onChange={(v) => update(i, { type: v, fields: {} })}
                options={Object.keys(grouped).flatMap((g) =>
                  grouped[g].map((t) => ({ value: t.type, label: `${t.label}${t.rich ? " ★" : ""}`, group: GROUP_LABELS[g] ?? g })),
                )}
              />
              {count !== undefined && !dirty && (
                <span className="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-3xs font-semibold text-emerald-700">
                  {sprintf(
                    /* translators: %d: number of published pages */
                    _n("Applies to %d page", "Applies to %d pages", count, "digispot-ai"),
                    count,
                  )}
                </span>
              )}
              <div className="ml-auto flex gap-1">
                <Button variant="outline" size="sm" disabled={i === 0} onClick={() => move(i, -1)} aria-label={__("Move up", "digispot-ai")}>
                  <ArrowUp />
                </Button>
                <Button variant="outline" size="sm" disabled={i === rules.length - 1} onClick={() => move(i, 1)} aria-label={__("Move down", "digispot-ai")}>
                  <ArrowDown />
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => {
                    setRules(rules.filter((_, j) => j !== i))
                    setDirty(true)
                  }}
                  aria-label={__("Delete template", "digispot-ai")}
                >
                  <Trash2 />
                </Button>
              </div>
            </div>

            <div className="space-y-2">
              <div className="flex items-center gap-2 text-2xs text-gray-600">
                {__("Apply when", "digispot-ai")}
                <AppSelect
                  size="sm"
                  className="w-auto min-w-[10rem]"
                  aria-label={__("Apply when", "digispot-ai")}
                  value={rule.match}
                  onChange={(v) => update(i, { match: v as "all" | "any" })}
                  options={[
                    { value: "all", label: __("all conditions match", "digispot-ai") },
                    { value: "any", label: __("any condition matches", "digispot-ai") },
                  ]}
                />
              </div>
              {rule.conditions.map((cond, c) => (
                <div key={c} className="flex items-center gap-2">
                  <AppSelect
                    size="sm"
                    className="w-auto min-w-[10rem]"
                    value={cond.kind}
                    onChange={(v) => setCondition(i, c, { kind: v as SchemaConditionKind, value: v === "front_page" ? true : "" })}
                    options={(Object.keys(KIND_LABELS) as SchemaConditionKind[]).map((k) => ({ value: k, label: KIND_LABELS[k] }))}
                  />
                  {valueInput(i, c, cond)}
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => update(i, { conditions: rule.conditions.filter((_, k) => k !== c) })}
                    aria-label={__("Remove condition", "digispot-ai")}
                  >
                    <Trash2 />
                  </Button>
                </div>
              ))}
              {rule.conditions.length === 0 && (
                <p className="text-2xs text-amber-700">{__("No conditions: this template applies to every page.", "digispot-ai")}</p>
              )}
              <Button variant="outline" size="sm" onClick={() => update(i, { conditions: [...rule.conditions, { kind: "post_type", value: "" }] })}>
                <Plus /> {__("Add condition", "digispot-ai")}
              </Button>
            </div>

            {fieldDefaults(i, rule)}
          </div>
        )
      })}

      <div className="flex flex-wrap items-center gap-2">
        <Button
          variant="outline"
          onClick={() => {
            setRules([...rules, newRule(rules.length)])
            setDirty(true)
          }}
        >
          <Plus /> {__("Add template", "digispot-ai")}
        </Button>
        <Button onClick={save} disabled={saving || !dirty}>
          {saving ? __("Saving…", "digispot-ai") : __("Save templates", "digispot-ai")}
        </Button>
        {matches?.capped && (
          <span className="text-3xs text-gray-500">
            {__("Counts cover your 2,000 most recent pages.", "digispot-ai")}
          </span>
        )}
      </div>
    </div>
  )
}
