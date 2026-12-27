/**
 * shadcn/ui primitives (new-york style, Radix base), trimmed to what the Snapsay admin uses.
 * Tokens come from the scoped CSS variables in admin.css.
 */
import * as React from 'react';
import { Slot } from '@radix-ui/react-slot';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import * as TabsPrimitive from '@radix-ui/react-tabs';
import * as SwitchPrimitive from '@radix-ui/react-switch';
import * as CheckboxPrimitive from '@radix-ui/react-checkbox';
import * as LabelPrimitive from '@radix-ui/react-label';
import * as SeparatorPrimitive from '@radix-ui/react-separator';
import { cva, type VariantProps } from 'class-variance-authority';
import { Check, X } from 'lucide-react';
import { cn } from '../lib/utils';

/* Button */
const buttonVariants = cva(
  'inline-flex shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-[8px] text-[13px] font-medium transition-[background-color,border-color,color,transform] duration-150 active:scale-[0.98] disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:stroke-[1.5]',
  {
    variants: {
      variant: {
        default: 'bg-[var(--primary)] text-[var(--primary-foreground)] hover:bg-[var(--primary-hover)]',
        outline:
          'border border-[var(--input)] bg-[var(--card)] text-[var(--foreground)] hover:bg-[var(--muted)]',
        ghost: 'text-[var(--secondary-foreground)] hover:bg-[var(--muted)] hover:text-[var(--foreground)]',
        destructive: 'bg-[var(--destructive)] text-white hover:bg-[var(--destructive-hover)]',
      },
      size: {
        default: 'h-[34px] px-3.5',
        sm: 'h-[30px] px-2.5 text-[12px]',
        icon: 'size-[34px]',
      },
    },
    defaultVariants: { variant: 'default', size: 'default' },
  },
);

export interface ButtonProps
  extends React.ButtonHTMLAttributes<HTMLButtonElement>,
    VariantProps<typeof buttonVariants> {
  asChild?: boolean;
}

export const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
  ({ className, variant, size, asChild = false, type, ...props }, ref) => {
    const Comp = asChild ? Slot : 'button';
    return (
      <Comp
        ref={ref}
        type={asChild ? undefined : (type ?? 'button')}
        className={cn(buttonVariants({ variant, size }), className)}
        {...props}
      />
    );
  },
);
Button.displayName = 'Button';

/* Badge */
const badgeVariants = cva(
  'inline-flex items-center gap-1.5 rounded-[6px] px-2 py-0.5 text-[12px] font-medium leading-4',
  {
    variants: {
      variant: {
        secondary: 'bg-[var(--muted)] text-[var(--secondary-foreground)]',
        outline: 'border border-[var(--input)] text-[var(--foreground)]',
        review: 'bg-[var(--safelight-soft)] text-[var(--safelight)]',
        good: 'bg-[var(--good-soft)] text-[var(--good)]',
        critical: 'bg-[var(--destructive-soft)] text-[var(--destructive)]',
      },
    },
    defaultVariants: { variant: 'secondary' },
  },
);

export function Badge({
  className,
  variant,
  ...props
}: React.HTMLAttributes<HTMLSpanElement> & VariantProps<typeof badgeVariants>) {
  return <span className={cn(badgeVariants({ variant }), className)} {...props} />;
}

/* Card */
export function Card({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return (
    <div
      className={cn(
        'rounded-[12px] border bg-[var(--card)] text-[var(--foreground)] shadow-[var(--shadow-xs)]',
        className,
      )}
      {...props}
    />
  );
}
export function CardHeader({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('flex flex-col gap-1 px-6 pt-5', className)} {...props} />;
}
export function CardTitle({ className, ...props }: React.HTMLAttributes<HTMLHeadingElement>) {
  return <h3 className={cn('text-[15px] font-medium leading-6 text-[var(--foreground)]', className)} {...props} />;
}
export function CardDescription({ className, ...props }: React.HTMLAttributes<HTMLParagraphElement>) {
  return (
    <p className={cn('text-[13px] leading-5 text-[var(--muted-foreground)]', className)} {...props} />
  );
}
export function CardContent({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('px-6 pb-6 pt-5', className)} {...props} />;
}

/* Input / Select / Label */
export const Input = React.forwardRef<HTMLInputElement, React.InputHTMLAttributes<HTMLInputElement>>(
  ({ className, type, ...props }, ref) => (
    <input
      ref={ref}
      type={type}
      className={cn(
        'snapsay-control h-9 w-full rounded-[8px] border border-[var(--input)] bg-[var(--card)] px-3 text-[13px] transition-colors placeholder:text-[var(--muted-foreground)] focus-visible:border-[var(--foreground)] disabled:opacity-50',
        className,
      )}
      {...props}
    />
  ),
);
Input.displayName = 'Input';

export const NativeSelect = React.forwardRef<
  HTMLSelectElement,
  React.SelectHTMLAttributes<HTMLSelectElement>
>(({ className, ...props }, ref) => (
  <select
    ref={ref}
    className={cn(
      'snapsay-control h-9 rounded-[8px] border border-[var(--input)] bg-[var(--card)] px-2.5 text-[13px] transition-colors focus-visible:border-[var(--foreground)]',
      className,
    )}
    {...props}
  />
));
NativeSelect.displayName = 'NativeSelect';

export const Label = React.forwardRef<
  React.ElementRef<typeof LabelPrimitive.Root>,
  React.ComponentPropsWithoutRef<typeof LabelPrimitive.Root>
>(({ className, ...props }, ref) => (
  <LabelPrimitive.Root ref={ref} className={cn('text-[13px] font-medium text-[var(--foreground)]', className)} {...props} />
));
Label.displayName = 'Label';

/* Switch / Checkbox */
export const Switch = React.forwardRef<
  React.ElementRef<typeof SwitchPrimitive.Root>,
  React.ComponentPropsWithoutRef<typeof SwitchPrimitive.Root>
>(({ className, ...props }, ref) => (
  <SwitchPrimitive.Root
    ref={ref}
    className={cn(
      'peer inline-flex h-5 w-9 shrink-0 items-center rounded-full border border-transparent bg-[#d4d4d8] transition-colors data-[state=checked]:bg-[var(--primary)] disabled:opacity-50',
      className,
    )}
    {...props}
  >
    <SwitchPrimitive.Thumb className="pointer-events-none block size-4 translate-x-0.5 rounded-full bg-white shadow-sm transition-transform data-[state=checked]:translate-x-[18px]" />
  </SwitchPrimitive.Root>
));
Switch.displayName = 'Switch';

export const Checkbox = React.forwardRef<
  React.ElementRef<typeof CheckboxPrimitive.Root>,
  React.ComponentPropsWithoutRef<typeof CheckboxPrimitive.Root>
>(({ className, ...props }, ref) => (
  <CheckboxPrimitive.Root
    ref={ref}
    className={cn(
      'flex size-4 shrink-0 items-center justify-center rounded-[4px] border border-[var(--input)] bg-[var(--card)] transition-colors data-[state=checked]:border-[var(--primary)] data-[state=checked]:bg-[var(--primary)] data-[state=checked]:text-white',
      className,
    )}
    {...props}
  >
    <CheckboxPrimitive.Indicator>
      <Check className="size-3 stroke-[2.25]" />
    </CheckboxPrimitive.Indicator>
  </CheckboxPrimitive.Root>
));
Checkbox.displayName = 'Checkbox';

/* Separator */
export function Separator({
  className,
  orientation = 'horizontal',
  ...props
}: React.ComponentPropsWithoutRef<typeof SeparatorPrimitive.Root>) {
  return (
    <SeparatorPrimitive.Root
      orientation={orientation}
      className={cn(
        'shrink-0 bg-[var(--border)]',
        orientation === 'horizontal' ? 'h-px w-full' : 'h-full w-px',
        className,
      )}
      {...props}
    />
  );
}

/* Skeleton */
export function Skeleton({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('rounded-[10px] bg-[var(--muted)]', className)} {...props} />;
}

/* Tabs */
export const Tabs = TabsPrimitive.Root;
export const TabsList = React.forwardRef<
  React.ElementRef<typeof TabsPrimitive.List>,
  React.ComponentPropsWithoutRef<typeof TabsPrimitive.List>
>(({ className, ...props }, ref) => (
  <TabsPrimitive.List
    ref={ref}
    className={cn(
      'inline-flex h-[34px] items-center gap-0.5 rounded-[10px] border bg-[var(--muted)] p-[3px]',
      className,
    )}
    {...props}
  />
));
TabsList.displayName = 'TabsList';
export const TabsTrigger = React.forwardRef<
  React.ElementRef<typeof TabsPrimitive.Trigger>,
  React.ComponentPropsWithoutRef<typeof TabsPrimitive.Trigger>
>(({ className, ...props }, ref) => (
  <TabsPrimitive.Trigger
    ref={ref}
    className={cn(
      'inline-flex h-[26px] items-center justify-center gap-1.5 rounded-[7px] px-2.5 text-[13px] font-medium text-[var(--muted-foreground)] transition-colors hover:text-[var(--foreground)] data-[state=active]:bg-[var(--card)] data-[state=active]:text-[var(--foreground)] data-[state=active]:shadow-[0_1px_2px_rgb(24_24_27/0.06),inset_0_0_0_1px_var(--border)]',
      className,
    )}
    {...props}
  />
));
TabsTrigger.displayName = 'TabsTrigger';
export const TabsContent = TabsPrimitive.Content;

function portalRoot(): HTMLElement | undefined {
  return document.getElementById('snapsay-admin-root') ?? undefined;
}

/* Sheet (right-side Dialog) */
export const Sheet = DialogPrimitive.Root;
export const SheetTitle = DialogPrimitive.Title;
export const SheetDescription = DialogPrimitive.Description;

export function SheetContent({
  className,
  children,
  closeLabel,
  ...props
}: React.ComponentPropsWithoutRef<typeof DialogPrimitive.Content> & { closeLabel: string }) {
  return (
    <DialogPrimitive.Portal container={portalRoot()}>
      <DialogPrimitive.Overlay className="fixed inset-0 z-[100000] bg-black/30" />
      <DialogPrimitive.Content
        className={cn(
          'snapsay-root-portal fixed inset-y-0 right-0 z-[100001] flex w-full max-w-[460px] flex-col overflow-y-auto overscroll-contain border-l bg-[var(--card)] shadow-[0_0_40px_rgb(0_0_0/0.08)]',
          className,
        )}
        {...props}
      >
        {children}
        <DialogPrimitive.Close asChild>
          <Button variant="ghost" size="icon" className="absolute right-4 top-4" aria-label={closeLabel}>
            <X />
          </Button>
        </DialogPrimitive.Close>
      </DialogPrimitive.Content>
    </DialogPrimitive.Portal>
  );
}

/* Confirm dialog (replaces window.confirm) */
export function ConfirmDialog({
  open,
  title,
  description,
  confirmLabel,
  cancelLabel,
  onConfirm,
  onCancel,
}: {
  open: boolean;
  title: string;
  description: string;
  confirmLabel: string;
  cancelLabel: string;
  onConfirm: () => void;
  onCancel: () => void;
}) {
  return (
    <DialogPrimitive.Root open={open} onOpenChange={(v) => !v && onCancel()}>
      <DialogPrimitive.Portal container={portalRoot()}>
        <DialogPrimitive.Overlay className="fixed inset-0 z-[100002] bg-black/30" />
        <DialogPrimitive.Content
          className="fixed left-1/2 top-1/2 z-[100003] w-[calc(100%-2rem)] max-w-[400px] -translate-x-1/2 -translate-y-1/2 rounded-[12px] border bg-[var(--card)] p-6 text-[var(--foreground)] shadow-[0_12px_36px_rgb(24_24_27/0.14)]"
        >
          <DialogPrimitive.Title className="text-[15px] font-medium">{title}</DialogPrimitive.Title>
          <DialogPrimitive.Description className="mt-1.5 text-[13px] leading-5 text-[var(--muted-foreground)]">
            {description}
          </DialogPrimitive.Description>
          <div className="mt-6 flex justify-end gap-2">
            <Button variant="outline" onClick={onCancel}>
              {cancelLabel}
            </Button>
            <Button variant="destructive" onClick={onConfirm}>
              {confirmLabel}
            </Button>
          </div>
        </DialogPrimitive.Content>
      </DialogPrimitive.Portal>
    </DialogPrimitive.Root>
  );
}
