'use client';

import * as React from 'react';
import {
  FormProvider,
  useController,
  useForm,
  useFormContext,
  type DefaultValues,
  type FieldPath,
  type FieldValues,
  type Resolver,
  type UseFormReturn,
} from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type { z } from 'zod';
import { Button, Checkbox, Combobox, DatePicker, Field, InlineAlert, Input, Select, Textarea, cn, type IsoDate, type SelectOption, useText } from '@eora/ui';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { patternsText } from '../text';

export type SubmitContext = {
  /** Stable for this form instance until a submission succeeds — the server deduplicates retries (CLAUDE.md: idempotent writes). */
  idempotencyKey: string;
};

export type SubmitResult = { ok: true; message?: string } | { ok: false; message: string; fieldErrors?: Record<string, string> };

type EoraFormProps<S extends z.ZodType<FieldValues, FieldValues>> = {
  schema: S;
  defaultValues: DefaultValues<z.input<S>>;
  onSubmit: (values: z.output<S>, ctx: SubmitContext) => Promise<SubmitResult>;
  /** Accessible name of the form. */
  label: string;
  children: React.ReactNode;
  submitLabel: string;
  /** Secondary actions (Cancel). */
  secondary?: React.ReactNode;
  className?: string;
  /** Render actions in a sticky footer (drawers / long forms). */
  stickyActions?: boolean;
  /** `stack`: full-width primary action (single-column task forms such as sign-in). Default `end`. */
  actionsLayout?: 'end' | 'stack';
  /** Told when the values first differ from the defaults and when they match again (unsaved-changes guard). */
  onDirtyChange?: (dirty: boolean) => void;
};

function newKey(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `k-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

/**
 * EoraForm — React Hook Form + Zod. Client validation mirrors (never replaces) server validation:
 * server field errors are mapped back onto fields, a summary lists all errors and receives focus,
 * the submit button is guarded against double submission and every attempt carries the same idempotency key.
 */
export function EoraForm<S extends z.ZodType<FieldValues, FieldValues>>({
  schema,
  defaultValues,
  onSubmit,
  label,
  children,
  submitLabel,
  secondary,
  className,
  stickyActions,
  actionsLayout = 'end',
  onDirtyChange,
}: EoraFormProps<S>) {
  const tx = useText(patternsText);
  const form = useForm<z.input<S>, unknown, z.output<S>>({
    resolver: zodResolver(schema as never) as unknown as Resolver<z.input<S>, unknown, z.output<S>>,
    defaultValues,
    mode: 'onTouched',
    // The error summary receives focus instead (it lists every error with a link to its field).
    shouldFocusError: false,
  });
  const dirty = form.formState.isDirty;
  React.useEffect(() => onDirtyChange?.(dirty), [dirty, onDirtyChange]);
  const [key, setKey] = React.useState(newKey);
  const [result, setResult] = React.useState<SubmitResult | null>(null);
  const summaryRef = React.useRef<HTMLDivElement>(null);
  const errors = form.formState.errors;
  const errorList = Object.entries(errors).flatMap(([name, e]) => (e && typeof e.message === 'string' ? [{ name, message: e.message }] : []));

  // Focus the error summary after it has rendered (an effect, not a frame guess).
  // RHF publishes formState in a later commit, so wait until the summary exists before moving focus.
  const [focusTick, setFocusTick] = React.useState(0);
  const handledTick = React.useRef(0);
  React.useEffect(() => {
    if (focusTick > handledTick.current && summaryRef.current) {
      handledTick.current = focusTick;
      summaryRef.current.focus();
    }
  });
  const focusSummary = () => setFocusTick((t) => t + 1);
  const onValid = async (values: z.output<S>) => {
    setResult(null);
    const res = await onSubmit(values, { idempotencyKey: key });
    setResult(res);
    if (res.ok) {
      setKey(newKey());
    } else {
      for (const [name, message] of Object.entries(res.fieldErrors ?? {})) form.setError(name as FieldPath<z.input<S>>, { type: 'server', message });
      focusSummary();
    }
  };

  const showSummary = form.formState.isSubmitted && (errorList.length > 0 || (result && !result.ok));

  return (
    <FormProvider {...(form as unknown as UseFormReturn<FieldValues>)}>
      <form aria-label={label} noValidate onSubmit={(e) => void form.handleSubmit(onValid, focusSummary)(e)} className={cn('flex flex-col gap-4', className)}>
        {showSummary ? (
          <div ref={summaryRef} tabIndex={-1} className="focus-visible:outline-2 focus-visible:outline-ring">
            <InlineAlert tone="danger" title={result && !result.ok ? result.message : tx.fixFields(errorList.length)}>
              {errorList.length ? (
                <ul className="m-0 list-disc pl-5">
                  {errorList.map((e) => (
                    <li key={e.name}>
                      <button type="button" className="text-left text-link underline" onClick={() => form.setFocus(e.name as FieldPath<z.input<S>>)}>
                        {e.message}
                      </button>
                    </li>
                  ))}
                </ul>
              ) : null}
              <p className="m-0 mt-1 text-xs">{tx.nothingSaved}</p>
            </InlineAlert>
          </div>
        ) : null}
        {result?.ok ? <InlineAlert tone="success" title={result.message ?? tx.saved} /> : null}
        {children}
        <div
          className={cn(
            'flex gap-2 pt-2',
            actionsLayout === 'stack' ? 'flex-col-reverse' : 'flex-wrap justify-end',
            stickyActions && 'sticky bottom-0 z-10 -mx-5 -mb-5 rounded-b-lg border-t border-line bg-surface px-5 py-3 max-md:-mx-4 max-md:-mb-4 max-md:px-4',
          )}
        >
          {secondary}
          <Button
            type="submit"
            variant="primary"
            className={actionsLayout === 'stack' ? 'w-full' : undefined}
            disabled={form.formState.isSubmitting}
            aria-disabled={form.formState.isSubmitting || undefined}
          >
            {form.formState.isSubmitting ? tx.submitting : submitLabel}
          </Button>
        </div>
      </form>
    </FormProvider>
  );
}

/* ------------------------------------------------------------- bound fields ------------------------------------------------------------- */

type BaseFieldProps = { name: string; label: string; hint?: React.ReactNode; required?: boolean; className?: string };

function useFieldError(name: string): string | undefined {
  const { formState } = useFormContext();
  const err = name
    .split('.')
    .reduce<unknown>((acc, k) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[k] : undefined), formState.errors) as
    { message?: unknown } | undefined;
  return typeof err?.message === 'string' ? err.message : undefined;
}

export function FormTextField({ name, label, hint, required, className, ...input }: BaseFieldProps & Omit<React.ComponentPropsWithRef<'input'>, 'name'>) {
  const { register } = useFormContext();
  const error = useFieldError(name);
  return (
    <Field label={label} hint={hint} error={error} required={required} className={className}>
      {(c) => <Input {...c} {...input} {...register(name)} />}
    </Field>
  );
}

export function FormTextareaField({ name, label, hint, required, className, ...rest }: BaseFieldProps & Omit<React.ComponentPropsWithRef<'textarea'>, 'name'>) {
  const { register } = useFormContext();
  const error = useFieldError(name);
  return (
    <Field label={label} hint={hint} error={error} required={required} className={className}>
      {(c) => <Textarea {...c} {...rest} {...register(name)} />}
    </Field>
  );
}

export function FormSelectField({
  name,
  label,
  hint,
  required,
  className,
  options,
  placeholder,
}: BaseFieldProps & { options: { value: string; label: string; description?: string }[]; placeholder?: string }) {
  const tx = useText(patternsText);
  const { field } = useController({ name });
  const error = useFieldError(name);
  return (
    <Field label={label} hint={hint} error={error} required={required} className={className}>
      {(c) => (
        <Select
          {...c}
          ref={field.ref}
          name={field.name}
          value={(field.value as string | undefined) ?? ''}
          onValueChange={field.onChange}
          onBlur={field.onBlur}
          options={options}
          placeholder={placeholder ?? tx.select}
          emptyLabel={required ? undefined : (placeholder ?? tx.none)}
        />
      )}
    </Field>
  );
}

/** One page of search results for a typeahead field; `more` when further rows match. */
export type SearchPage = { options: SelectOption[]; more: boolean };

/**
 * Single choice from a long list, looked up on the server as the user types (EoraCombobox): the search waits until typing
 * pauses (250 ms), asks for one page only, and keeps each answer for a while, so a long master list never loads at once.
 * `search` answers a query; `label` names the chosen value when it is not among the results (e.g. an edit form).
 */
export function FormSearchField({
  name,
  label,
  hint,
  required,
  className,
  placeholder,
  queryKey,
  search,
  labelOf,
}: BaseFieldProps & {
  placeholder?: string;
  /** Identifies the list in the cache, e.g. `['picker', 'receivedItems']`. */
  queryKey: readonly unknown[];
  search: (query: string, signal: AbortSignal) => Promise<SearchPage>;
  labelOf: (value: string, signal: AbortSignal) => Promise<string | undefined>;
}) {
  const tx = useText(patternsText);
  const { field } = useController({ name });
  const error = useFieldError(name);
  const [query, setQuery] = React.useState('');
  const [debounced, setDebounced] = React.useState('');
  React.useEffect(() => {
    const t = window.setTimeout(() => setDebounced(query.trim()), 250);
    return () => window.clearTimeout(t);
  }, [query]);
  const results = useQuery({
    queryKey: [...queryKey, 'search', debounced],
    queryFn: ({ signal }) => search(debounced, signal),
    placeholderData: keepPreviousData,
    staleTime: 60_000,
  });
  const value = (field.value as string | undefined) ?? '';
  const [chosen, setChosen] = React.useState<{ value: string; label: string } | null>(null);
  const known = chosen?.value === value ? chosen.label : results.data?.options.find((o) => o.value === value)?.label;
  const named = useQuery({
    queryKey: [...queryKey, 'label', value],
    queryFn: ({ signal }) => labelOf(value, signal),
    enabled: value !== '' && known === undefined,
    staleTime: 60_000,
  });
  return (
    <Field label={label} hint={hint} error={error} required={required} className={className}>
      {(c) => (
        <Combobox
          {...c}
          aria-label={label}
          ref={field.ref}
          name={field.name}
          value={value}
          selectedLabel={known ?? named.data ?? undefined}
          onValueChange={(v) => {
            const option = results.data?.options.find((o) => o.value === v);
            setChosen(option ? { value: v, label: option.label } : null);
            field.onChange(v);
          }}
          onBlur={field.onBlur}
          query={query}
          onQueryChange={setQuery}
          // a lookup that failed is asked again when the list opens again, as its message says
          onOpen={() => (results.isError ? void results.refetch() : undefined)}
          options={results.data?.options ?? []}
          loading={results.isFetching || query.trim() !== debounced}
          more={results.data?.more}
          error={results.isError ? tx.listNotLoaded : undefined}
          placeholder={placeholder ?? tx.select}
          searchPlaceholder={tx.typeCode}
          emptyLabel={required ? undefined : tx.none}
        />
      )}
    </Field>
  );
}

/** Calendar date (`YYYY-MM-DD` or empty) chosen in the EORA calendar popover — never the browser's native date input. */
export function FormDateField({
  name,
  label,
  hint,
  required,
  className,
  min,
  max,
  today,
  placeholder,
}: BaseFieldProps & { min?: IsoDate; max?: IsoDate; today?: IsoDate; placeholder?: string }) {
  const { field } = useController({ name });
  const error = useFieldError(name);
  return (
    <Field label={label} hint={hint} error={error} required={required} className={className}>
      {(c) => (
        <DatePicker
          {...c}
          ref={field.ref}
          label={label}
          value={(field.value as string | undefined) ?? ''}
          onChange={field.onChange}
          onBlur={field.onBlur}
          min={min}
          max={max}
          today={today}
          placeholder={placeholder}
          clearable={!required}
        />
      )}
    </Field>
  );
}

/** Quantity + UOM in one control (QuantityWithUom rule): decimals per UOM, numeric keypad on phones. */
export function FormQuantityField({ name, label, hint, required, className, uom, decimals }: BaseFieldProps & { uom: string; decimals: number }) {
  const tx = useText(patternsText);
  const { register } = useFormContext();
  const error = useFieldError(name);
  return (
    <Field label={label} hint={hint ?? tx.uomDecimals(uom, decimals)} error={error} required={required} className={className}>
      {(c) => (
        <div className="relative">
          <Input {...c} inputMode={decimals ? 'decimal' : 'numeric'} autoComplete="off" className="pr-14 text-right tabular-nums" {...register(name)} />
          <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-[13px] text-ink-2">
            {uom}
          </span>
        </div>
      )}
    </Field>
  );
}

/**
 * Several choices from a short list (e.g. the machines an operation may run on): a fieldset of checkboxes bound to a
 * `string[]` value. Keyboard and screen readers get native checkboxes; an empty list shows `emptyText` instead.
 */
export function FormCheckboxListField({
  name,
  label,
  hint,
  className,
  options,
  emptyText,
}: Omit<BaseFieldProps, 'required'> & { options: { value: string; label: string; description?: string }[]; emptyText: string }) {
  const { field } = useController({ name });
  const error = useFieldError(name);
  const id = React.useId();
  const value = (field.value as string[] | undefined) ?? [];
  const toggle = (v: string, on: boolean) => field.onChange(on ? [...value, v] : value.filter((x) => x !== v));
  return (
    <fieldset className={cn('m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0', className)} aria-describedby={hint || error ? `${id}-help` : undefined}>
      <legend className="mb-1.5 p-0 text-[13px] font-medium text-ink">{label}</legend>
      {options.length === 0 ? (
        <p className="m-0 text-[13px] text-ink-2">{emptyText}</p>
      ) : (
        <ul className="m-0 flex list-none flex-col gap-1 p-0">
          {options.map((o) => (
            <li key={o.value}>
              <label className="flex min-h-9 cursor-pointer items-start gap-2.5 py-1 text-[13.5px] text-ink max-md:min-h-11">
                <Checkbox
                  checked={value.includes(o.value)}
                  onChange={(e) => toggle(o.value, e.currentTarget.checked)}
                  onBlur={field.onBlur}
                  className="mt-0.5"
                />
                <span className="min-w-0">
                  {o.label}
                  {o.description ? <span className="block text-[12px] text-ink-2">{o.description}</span> : null}
                </span>
              </label>
            </li>
          ))}
        </ul>
      )}
      {hint || error ? (
        <div id={`${id}-help`} className="text-[12px]">
          {hint ? <p className="m-0 text-ink-2">{hint}</p> : null}
          {error ? <p className="m-0 text-stat-err-fg">{error}</p> : null}
        </div>
      ) : null}
    </fieldset>
  );
}
