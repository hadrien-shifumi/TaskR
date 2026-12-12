import type { Meta, StoryObj } from '@storybook/react'
import { useState } from 'react'

import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectLabel,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'

const STATUSES = [
  { value: 'backlog', label: 'Backlog' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'done', label: 'Done' },
]

const PEOPLE = [
  { value: 'ada', label: 'Ada Lovelace', group: 'Team' },
  { value: 'grace', label: 'Grace Hopper', group: 'Team' },
  { value: 'alan', label: 'Alan Turing', group: 'Reviewers' },
]

const meta = {
  title: 'UI/Select',
  component: Select,
  tags: ['autodocs'],
} satisfies Meta<typeof Select>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Playground: Story = {
  render: () => {
    const [status, setStatus] = useState('in_progress')

    return (
      <div className="flex max-w-xs flex-col gap-2">
        <Label htmlFor="select-status">Status</Label>
        <Select
          value={status}
          onValueChange={(value) => {
            if (value) setStatus(value);
          }}
        >
          <SelectTrigger id="select-status">
            <SelectValue>
              {STATUSES.find((item) => item.value === status)?.label ?? ''}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            {STATUSES.map((item) => (
              <SelectItem key={item.value} value={item.value}>
                {item.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <p className="text-sm text-muted-foreground">Selected: {status}</p>
      </div>
    )
  },
}

export const WithPlaceholder: Story = {
  render: () => {
    const [status, setStatus] = useState('')

    return (
      <Select value={status} onValueChange={(value) => value && setStatus(value)}>
        <SelectTrigger className="w-44">
          <SelectValue>
            {STATUSES.find((item) => item.value === status)?.label ?? 'Select a status'}
          </SelectValue>
        </SelectTrigger>
        <SelectContent>
          {STATUSES.map((item) => (
            <SelectItem key={item.value} value={item.value}>
              {item.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    )
  },
}

export const Disabled: Story = {
  render: () => {
    const [status] = useState('backlog')

    return (
      <Select value={status} disabled>
        <SelectTrigger className="w-44">
          <SelectValue>
            {STATUSES.find((item) => item.value === status)?.label ?? ''}
          </SelectValue>
        </SelectTrigger>
        <SelectContent>
          {STATUSES.map((item) => (
            <SelectItem key={item.value} value={item.value}>
              {item.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    )
  },
}

export const WithGroups: Story = {
  render: () => {
    const [person, setPerson] = useState('')

    return (
      <Select value={person} onValueChange={(value) => value && setPerson(value)}>
        <SelectTrigger className="w-44">
          <SelectValue>
            {PEOPLE.find((item) => item.value === person)?.label ?? 'Assign to…'}
          </SelectValue>
        </SelectTrigger>
        <SelectContent>
          {['Team', 'Reviewers'].map((group) => (
            <SelectGroup key={group}>
              <SelectLabel>{group}</SelectLabel>
              {PEOPLE.filter((item) => item.group === group).map((item) => (
                <SelectItem key={item.value} value={item.value}>
                  {item.label}
                </SelectItem>
              ))}
            </SelectGroup>
          ))}
        </SelectContent>
      </Select>
    )
  },
}
