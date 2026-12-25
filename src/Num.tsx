import { Input } from '@pterodactyl/sdk';
import { useState } from 'react';

/** 0.0000009 and not 9e-7. */
const plain = (value: number) => (Number.isFinite(value) ? (Math.abs(value) < 1e-6 && value !== 0 ? value.toFixed(12).replace(/0+$/, '') : String(value)) : '');

/** A number while it is being typed: "0.0" stays as it is written. */
export function Num({ id, value, disabled, min, max, step = 'any', label, onChange }: { id: string; value: number; disabled?: boolean; min?: number; max?: number; step?: number | 'any'; label?: string; onChange: (value: number) => void }) {
    const [text, setText] = useState<string | null>(null);
    const shown = text !== null && Number(text) === value ? text : plain(value);
    const [open, setOpen] = useState<string | null>(null);
    return (
        <Input
            id={id}
            type='number'
            dir='ltr'
            aria-label={label}
            disabled={disabled}
            min={min}
            max={max}
            step={step}
            value={open ?? shown}
            onChange={(event) => {
                const next = event.target.value;
                const number = Number(next);
                const good = next !== '' && Number.isFinite(number) && (min === undefined || number >= min) && (max === undefined || number <= max) && (step !== 1 || Number.isInteger(number));
                // Half typed or not possible: it stays in the field, and what counted before counts on.
                setOpen(good ? null : next);
                if (good) {
                    setText(next);
                    onChange(number);
                }
            }}
            onBlur={() => setOpen(null)}
        />
    );
}
