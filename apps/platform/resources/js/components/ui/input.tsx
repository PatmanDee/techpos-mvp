import type { LucideIcon } from "lucide-react"
import * as React from "react"

import { cn } from "@/lib/utils"

const SIZING = /^(?:[a-z0-9-]+:)*(?:w|min-w|max-w|flex|basis|grow|shrink)(?:-|$)/

/**
 * A text field. With `icon`, the icon sits inside the field on the left and
 * turns primary while the field has focus (Sneat "vertical form with icons").
 */
function Input({
  className,
  type,
  icon: Icon,
  ...props
}: React.ComponentProps<"input"> & { icon?: LucideIcon }) {
  // With an icon the field sits in a wrapper: sizing classes (w-32,
  // min-w-60, flex-1...) belong on the wrapper, the rest on the input.
  const classes = (className ?? "").split(/\s+/).filter(Boolean)
  const sizing = Icon ? classes.filter((c) => SIZING.test(c)) : []
  const own = Icon ? classes.filter((c) => !SIZING.test(c)) : classes

  const input = (
    <input
      type={type}
      data-slot="input"
      className={cn(
        "peer border-input file:text-foreground placeholder:text-muted-foreground selection:bg-primary selection:text-primary-foreground flex h-[2.375rem] w-full min-w-0 rounded-md border bg-transparent px-3.5 py-1 text-base transition-[border-color,box-shadow] outline-none hover:border-muted-foreground/60 file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-[0.9375rem]",
        "focus-visible:border-primary focus-visible:shadow-[var(--primary-shadow)] focus-visible:hover:border-primary",
        "aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
        Icon && "pl-10",
        own
      )}
      {...props}
    />
  )

  if (!Icon) {
    return input
  }

  return (
    <div className={cn("relative", sizing.length > 0 ? sizing : "w-full")}>
      {input}
      <Icon
        aria-hidden="true"
        className="text-muted-foreground peer-focus-visible:text-primary peer-aria-invalid:text-destructive pointer-events-none absolute top-1/2 left-3.5 size-[1.125rem] -translate-y-1/2 transition-colors"
      />
    </div>
  )
}

export { Input }
