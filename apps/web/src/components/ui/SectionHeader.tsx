import React from 'react';
import { cn } from '@/lib/utils';
import Heading from './Heading';
import Text from './Text';

interface SectionHeaderProps {
  badgeText?: string;
  badgeIcon?: React.ReactNode;
  title: string;
  titleIcon?: React.ReactNode;
  description?: string;
  counterText?: string;
  action?: React.ReactNode;
  className?: string;
}

export default function SectionHeader({
  badgeText,
  badgeIcon,
  title,
  titleIcon,
  description,
  counterText,
  action,
  className,
}: SectionHeaderProps) {
  return (
    <div className={cn('mb-8 border-b border-white/[0.08] pb-6', className)}>
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          {badgeText && (
            <div className="inline-flex items-center space-x-1.5 px-2.5 py-1 rounded-lg bg-[#171B20] border border-white/[0.08] text-[#E5B45F] text-[11px] font-semibold uppercase tracking-wider mb-2.5">
              {badgeIcon}
              <span>{badgeText}</span>
            </div>
          )}
          <Heading
            as="h1"
            size="2xl"
            className="flex items-center space-x-3 tracking-tight text-[#F5F5F5]"
          >
            {titleIcon && <span className="text-[#E5B45F] flex-shrink-0">{titleIcon}</span>}
            <span>{title}</span>
          </Heading>
          {description && (
            <Text variant="subtitle" size="sm" className="mt-1.5 max-w-2xl text-[#A7ADB8]">
              {description}
            </Text>
          )}
        </div>

        <div className="flex items-center space-x-3 self-start sm:self-auto">
          {counterText && (
            <div className="flex items-center space-x-2 text-xs text-[#A7ADB8] bg-[#171B20] border border-white/[0.08] px-3.5 py-1.5 rounded-lg">
              <span className="w-2 h-2 rounded-full bg-[#E5B45F]" />
              <span className="font-semibold text-[#F5F5F5]">{counterText}</span>
            </div>
          )}
          {action}
        </div>
      </div>
    </div>
  );
}

