/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

/* eslint-disable max-lines */
// Test stand-ins for the Studio components of the ad hoc import, and the English catalogue behind t()
import fs from 'node:fs'
import path from 'node:path'
import React from 'react'
import { Upload, type UploadProps } from 'antd'
import { PickerGroupView, type PickerGroup, type PickerItem } from './ad-hoc-import-picker'

const catalogue: Record<string, string> = Object.fromEntries(
  fs.readFileSync(path.resolve(__dirname, '../../../../../src/Resources/translations/studio.en.yaml'), 'utf8')
    .split('\n')
    .map((line) => /^([\w.-]+): (.*)$/.exec(line))
    .filter((match): match is RegExpExecArray => match !== null)
    .map((match) => [match[1], match[2].replace(/^'(.*)'$/, '$1').replace(/''/g, "'")])
)

// Studio's own names of two field types, which its catalogue holds and this bundle's does not
catalogue['field-definition.input'] = 'Input'
catalogue['field-definition.many-to-one-relation'] = 'Many-to-One Relation'

// as i18next does for English: a count picks the key's _one or _other form when it has them
const pluralOf = (key: string, values: Record<string, unknown>): string => {
  if (typeof values.count !== 'number' || catalogue[key] !== undefined) {
    return key
  }

  return `${key}_${values.count === 1 ? 'one' : 'other'}`
}

export const translate = (key: string, values: Record<string, unknown> = {}): string => {
  const text = catalogue[pluralOf(key, values)]
  if (text === undefined) {
    throw new Error(`No text for ${key} in the catalogue`)
  }

  // as i18next's built-in formatter: '{{count, number}}' writes the number as English does
  return text.replace(/{{(\w+)(, number)?}}/g, (_, name: string, number?: string) =>
    number !== undefined ? Number(values[name]).toLocaleString('en') : String(values[name]))
}

// class names are not under test; each style key becomes its own name
export const createStyles = () => () => ({ styles: new Proxy({}, { get: (_target, key) => String(key) }) })

export const useTranslation = (): { t: typeof translate, i18n: { language: string, exists: (key: string) => boolean } } => ({
  t: translate,
  i18n: { language: 'en', exists: (key) => catalogue[key] !== undefined }
})

interface WithChildren {
  children?: React.ReactNode
}

interface SelectProps {
  id?: string
  disabled?: boolean
  placeholder?: string
  value?: string
  options?: Array<{ value: string, label: string, disabled?: boolean }>
  onChange?: (value: string) => void
  'aria-label'?: string
}

export const components = {
  Alert: ({ message, description, action, type }: { message: string, description?: string, action?: React.ReactNode, type?: string }) => (
    <div
      data-type={ type }
      role="alert"
    >
      <strong>{ message }</strong>
      <span>{ description }</span>
      { action }
    </div>
  ),
  Button: ({ children, disabled, onClick, href, icon, size, 'aria-label': label }: WithChildren & { disabled?: boolean, onClick?: () => void, href?: string, icon?: React.ReactNode, size?: string, 'aria-label'?: string }) => href !== undefined ? <a href={ href }>{ children }</a> : (
    <button
      aria-label={ label }
      data-size={ size }
      disabled={ disabled }
      onClick={ onClick }
      type="button"
    >
      { icon }
      { children }
    </button>
  ),
  Card: ({ children, contentPadding, footer, ...props }: WithChildren & React.HTMLAttributes<HTMLDivElement> & { contentPadding?: unknown, footer?: React.ReactNode }) => (
    <div
      data-content-padding={ JSON.stringify(contentPadding) }
      data-testid="studio-card"
      { ...props }
    >
      { children }
      { footer }
    </div>
  ),
  Collapse: ({ items, activeKeys = [], onChange }: { items: Array<{ key: string, label: React.ReactNode, subLabel?: React.ReactNode, extra?: React.ReactNode, children: React.ReactNode }>, activeKeys?: string[], onChange?: (keys: string[]) => void }) => (
    <div>
      { items.map(({ key, label, subLabel, extra, children }) => (
        <div key={ key }>
          <button
            aria-expanded={ activeKeys.includes(key) }
            onClick={ () => { onChange?.(activeKeys.includes(key) ? [] : [key]) } }
            type="button"
          >
            { label }
            { subLabel }
            { extra }
          </button>
          { activeKeys.includes(key) && children }
        </div>
      )) }
    </div>
  ),
  ColumnPicker: ({ groups, onSelect, emptyText }: { groups: PickerGroup[], onSelect: (item: PickerItem) => void, emptyText?: string }) => (
    <div role="tree">
      { groups.length === 0 && <span>{ emptyText }</span> }
      { groups.map((group) => (
        <PickerGroupView
          group={ group }
          key={ group.key }
          onSelect={ onSelect }
        />
      )) }
    </div>
  ),
  Content: ({ children, loading, padding }: WithChildren & { loading?: boolean, padding?: { top?: string } }) => (
    <main
      aria-busy={ loading }
      data-padding-top={ padding?.top }
    >
      { children }
    </main>
  ),
  ContentLayout: ({ children, renderTopBar, renderToolbar }: WithChildren & { renderTopBar?: React.ReactNode, renderToolbar?: React.ReactNode }) => (
    <div>
      <header>{ renderTopBar }</header>
      { children }
      <footer>{ renderToolbar }</footer>
    </div>
  ),
  // Studio's drop zone is antd's Dragger with the props handed in
  FileDropZone: ({ uploadProps, dragDropLabel }: { uploadProps: UploadProps, dragDropLabel?: string }) => (
    <Upload.Dragger { ...uploadProps }>{ dragDropLabel }</Upload.Dragger>
  ),
  Flex: ({ children, role, onClick, onFocus, 'aria-label': label, 'aria-labelledby': labelledBy, 'aria-current': current }: WithChildren & { role?: string, onClick?: () => void, onFocus?: () => void, 'aria-label'?: string, 'aria-labelledby'?: string, 'aria-current'?: 'true' }) => (
    <div
      aria-current={ current }
      aria-label={ label }
      aria-labelledby={ labelledBy }
      onClick={ onClick }
      onFocus={ onFocus }
      onKeyDown={ onClick }
      role={ role }
    >
      { children }
    </div>
  ),
  Form: Object.assign(({ children }: WithChildren) => <form>{ children }</form>, {
    Item: ({ children, label, extra, htmlFor }: WithChildren & { label?: React.ReactNode, extra?: React.ReactNode, htmlFor?: string }) => (
      <div>
        <label htmlFor={ htmlFor }>{ label }</label>
        { children }
        <small>{ extra }</small>
      </div>
    )
  }),
  FormKit: {
    Panel: ({ children, title }: WithChildren & { title?: string }) => (
      <section aria-label={ title }>{ children }</section>
    )
  },
  Grid: ({ columns, data, docked, isLoading, setRowId }: {
    columns: Array<{
      id: string
      header: string | (() => React.ReactNode)
      accessorFn: (row: unknown) => string
      cell?: (context: { getValue: () => string, row: { original: unknown } }) => React.ReactNode
      size?: number
      meta?: { autoWidth?: boolean }
    }>
    data: unknown[]
    docked?: boolean
    isLoading?: boolean
    setRowId?: (row: unknown) => string
  }) => (
    <table
      aria-busy={ isLoading }
      data-docked={ docked === true ? 'true' : undefined }
    >
      <thead>
        <tr>
          { columns.map((column) => (
            <th
              data-auto-width={ column.meta?.autoWidth === true ? 'true' : undefined }
              data-size={ column.size }
              key={ column.id }
            >
              { typeof column.header === 'function' ? column.header() : column.header }
            </th>
          )) }
        </tr>
      </thead>
      <tbody>
        { data.map((row) => (
          <tr key={ setRowId === undefined ? JSON.stringify(row) : setRowId(row) }>
            { columns.map((column) => (
              <td key={ column.id }>
                { column.cell === undefined
                  ? column.accessorFn(row)
                  : column.cell({ getValue: () => column.accessorFn(row), row: { original: row } }) }
              </td>
            )) }
          </tr>
        )) }
      </tbody>
    </table>
  ),
  Icon: ({ value }: { value: string }) => (
    <i
      aria-hidden
      data-icon={ value }
    />
  ),
  Spin: () => <output />,
  IconButton: ({ onClick, 'aria-label': label }: { onClick?: () => void, 'aria-label'?: string }) => (
    <button
      aria-label={ label }
      onClick={ onClick }
      type="button"
    />
  ),
  LanguageSelection: ({ languages, selectedLanguage, onSelectLanguage }: { languages: string[], selectedLanguage: string, onSelectLanguage: (language: string) => void }) => (
    <select
      aria-label="Language"
      onChange={ (event) => { onSelectLanguage(event.target.value) } }
      value={ selectedLanguage }
    >
      { languages.map((language) => (
        <option
          key={ language }
          value={ language }
        >
          { language }
        </option>
      )) }
    </select>
  ),
  Tabs: ({ items, activeKey, onChange }: { items: Array<{ key: string, label: string, disabled?: boolean, children: React.ReactNode }>, activeKey: string, onChange?: (key: string) => void }) => (
    <div>
      <div role="tablist">
        { items.map(({ key, label, disabled }) => (
          <button
            aria-selected={ key === activeKey }
            disabled={ disabled }
            key={ key }
            onClick={ () => onChange?.(key) }
            role="tab"
            type="button"
          >
            { label }
          </button>
        )) }
      </div>
      { items.find(({ key }) => key === activeKey)?.children }
    </div>
  ),
  Input: ({ id, value, onBlur, onChange, 'aria-label': label, placeholder }: { id?: string, value?: string, onBlur?: React.FocusEventHandler<HTMLInputElement>, onChange?: React.ChangeEventHandler<HTMLInputElement>, 'aria-label'?: string, placeholder?: string }) => (
    <input
      aria-label={ label }
      id={ id }
      onBlur={ onBlur }
      onChange={ onChange }
      placeholder={ placeholder }
      value={ value }
    />
  ),
  ManyToOneRelationPath: ({ value, onChange }: { value?: string | null, onChange?: (value: string | null) => void }) => (
    <input
      aria-label="folder"
      onChange={ (event) => { onChange?.(event.target.value === '' ? null : event.target.value) } }
      value={ value ?? '' }
    />
  ),
  ModalFooter: ({ children }: WithChildren) => <footer>{ children }</footer>,
  Pagination: ({ current = 1, total = 0, defaultPageSize = 10, showTotal, onChange }: { current?: number, total?: number, defaultPageSize?: number, showTotal?: (total: number) => string, onChange?: (page: number, pageSize: number) => void }) => (
    <nav aria-label="pages">
      <span>{ showTotal?.(total) }</span>
      <span>{ `${current} / ${Math.max(1, Math.ceil(total / defaultPageSize))}` }</span>
      <button
        aria-label="next page"
        onClick={ () => { onChange?.(current + 1, defaultPageSize) } }
        type="button"
      />
    </nav>
  ),
  Progress: ({ percent, status, strokeColor }: { percent?: number, status?: string, strokeColor?: string }) => (
    <progress
      data-status={ status }
      data-stroke={ strokeColor }
      max={ 100 }
      value={ percent }
    />
  ),
  Segmented: ({ options, value, onChange }: { options: Array<{ value: string, label: string, disabled?: boolean }>, value: string, onChange?: (value: string) => void }) => (
    <div role="radiogroup">
      { options.map((option) => (
        <button
          aria-checked={ option.value === value }
          disabled={ option.disabled }
          key={ option.value }
          onClick={ () => { onChange?.(option.value) } }
          role="radio"
          type="button"
        >
          { option.label }
        </button>
      )) }
    </div>
  ),
  Select: ({ id, disabled, placeholder, value, options, onChange, 'aria-label': label }: SelectProps) => (
    <select
      aria-label={ label }
      disabled={ disabled }
      id={ id }
      onChange={ (event) => { onChange?.(event.target.value) } }
      value={ value ?? '' }
    >
      <option value="">{ placeholder }</option>
      { options?.map((option) => (
        <option
          disabled={ option.disabled }
          key={ option.value }
          value={ option.value }
        >
          { option.label }
        </option>
      )) }
    </select>
  ),
  SearchInput: ({ value, placeholder, onChange, 'aria-label': label }: { value?: string, placeholder?: string, onChange?: React.ChangeEventHandler<HTMLInputElement>, 'aria-label'?: string }) => (
    <input
      aria-label={ label }
      onChange={ onChange }
      placeholder={ placeholder }
      type="search"
      value={ value }
    />
  ),
  Skeleton: () => <div aria-busy="true" />,
  Tooltip: ({ children }: WithChildren) => <>{ children }</>,
  Space: ({ children }: WithChildren) => <div>{ children }</div>,
  Steps: ({ current, items, onChange }: { current: number, items: Array<{ title: string, disabled?: boolean }>, onChange?: (step: number) => void }) => (
    <ol>
      { items.map((item, index) => (
        <li
          aria-current={ index === current ? 'step' : undefined }
          key={ item.title }
        >
          { onChange === undefined || item.disabled === true
            ? item.title
            : (
              <button
                onClick={ () => { onChange(index) } }
                type="button"
              >
                { item.title }
              </button>
              ) }
        </li>
      )) }
    </ol>
  ),
  Toolbar: ({ children, theme, padding }: WithChildren & { theme?: 'primary' | 'secondary', padding?: object }) => (
    <div
      data-padding={ padding === undefined ? undefined : JSON.stringify(padding) }
      data-theme={ theme ?? 'primary' }
      role="toolbar"
    >
      { children }
    </div>
  ),
  Tag: ({ children, icon }: WithChildren & { icon?: React.ReactNode }) => <mark>{ icon }{ children }</mark>,
  Text: ({ children, id, ellipsis }: WithChildren & { id?: string, ellipsis?: unknown }) => (
    <span
      data-ellipsis={ ellipsis === undefined ? undefined : 'true' }
      id={ id }
    >{ children }</span>
  ),
  // the tooltip icon's text stands beside the label, as the tooltip shows it on hover
  Switch: ({ checked, labelRight, tooltip, onChange }: { checked?: boolean, labelRight?: string, tooltip?: string, onChange?: (checked: boolean) => void }) => (
    <>
      <label>
        <input
          checked={ checked }
          onChange={ (event) => { onChange?.(event.target.checked) } }
          type="checkbox"
        />
        { labelRight }
      </label>
      { tooltip !== undefined && <span role="tooltip">{ tooltip }</span> }
    </>
  )
}

export const formatDataUnit = (bytes: number, precision: number): string => {
  if (bytes === 0) return '0 B'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const power = Math.min(Math.floor(Math.log(bytes) / Math.log(1000)), units.length - 1)

  return `${(bytes / Math.pow(1000, power)).toFixed(precision)} ${units[power]}`
}
