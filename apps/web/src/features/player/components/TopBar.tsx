'use client';

import React, { useState } from 'react';
import { ArrowLeft, Radio, HelpCircle, X } from 'lucide-react';
import { useLocaleText } from '@/providers';

interface TopBarProps {
  title: string;
  sourceBadge?: string;
  isLive?: boolean;
  onBack?: () => void;
}

export default function TopBar({
  title,
  sourceBadge = 'HD',
  isLive = false,
  onBack,
}: TopBarProps) {
  const tr = useLocaleText();
  const [showShortcuts, setShowShortcuts] = useState(false);

  return (
    <div className="absolute top-0 left-0 right-0 z-20 px-3 sm:px-6 py-2.5 sm:py-4 bg-gradient-to-b from-black/90 via-black/40 to-transparent flex items-center justify-between pointer-events-auto transition-opacity duration-300">
      <div className="flex items-center space-x-2.5 sm:space-x-3 min-w-0 pr-2 sm:pr-4">
        {onBack && (
          <button
            onClick={onBack}
            className="p-2 min-w-[40px] min-h-[40px] rounded-lg bg-[#171B20]/90 hover:bg-[#E5B45F] text-[#F5F5F5] hover:text-[#090B0D] border border-white/[0.12] transition-colors cursor-pointer flex-shrink-0 flex items-center justify-center"
            title={tr("Go Back")}
            aria-label={tr("Back")}
          >
            <ArrowLeft className="w-4 h-4" />
          </button>
        )}

        <div className="flex items-center space-x-2.5 min-w-0">
          {isLive ? (
            <span className="inline-flex items-center space-x-1.5 px-2.5 py-0.5 rounded text-[11px] font-bold bg-[#EF4444] text-white uppercase tracking-wider flex-shrink-0">
              <Radio className="w-3 h-3" />
              <span>{tr("LIVE")}</span>
            </span>
          ) : (
            <span className="w-2 h-2 rounded-full bg-[#E5B45F] flex-shrink-0" />
          )}

          <h2 className="text-[#F5F5F5] font-bold text-sm sm:text-base lg:text-lg tracking-tight truncate max-w-sm sm:max-w-md md:max-w-xl">
            {title}
          </h2>
        </div>
      </div>

      <div className="flex items-center space-x-2 flex-shrink-0">
        {/* Source Resolution Badge */}
        <span className="hidden sm:inline-flex px-2.5 py-1 rounded-lg text-[10px] sm:text-xs font-bold tracking-wider uppercase bg-[#171B20]/90 text-[#E5B45F] border border-white/[0.12]">
          {sourceBadge}
        </span>

        {/* Keyboard Shortcuts Help Button */}
        <button
          onClick={() => setShowShortcuts(!showShortcuts)}
          className="p-2 rounded-lg bg-black/40 hover:bg-white/10 text-gray-300 hover:text-white border border-white/10 transition-colors cursor-pointer"
          title={tr("Keyboard Shortcuts")}
          aria-label={tr("Keyboard Shortcuts")}
        >
          <HelpCircle className="w-4 h-4" />
        </button>
      </div>

      {/* Shortcuts Modal Popover */}
      {showShortcuts && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-md">
          <div className="bg-[#0b1017] border border-[#E5B869]/30 rounded-2xl max-w-sm w-full p-5 space-y-4 shadow-2xl relative">
            <div className="flex items-center justify-between pb-2 border-b border-white/10">
              <h3 className="text-sm font-bold text-white flex items-center space-x-2">
                <span className="text-[#E5B869]">⌨</span>
                <span>{tr("Keyboard Shortcuts")}</span>
              </h3>
              <button
                onClick={() => setShowShortcuts(false)}
                className="p-1 rounded-md text-gray-400 hover:text-white transition-colors cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="space-y-2 text-xs">
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Play / Pause")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">{tr("Space / K")}</kbd>
              </div>
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Rewind 10 Seconds")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">{tr("← / J")}</kbd>
              </div>
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Forward 10 Seconds")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">{tr("→ / L")}</kbd>
              </div>
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Volume Up / Down")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">↑ / ↓</kbd>
              </div>
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Mute / Unmute")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">M</kbd>
              </div>
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Toggle Fullscreen")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">F</kbd>
              </div>
              <div className="flex justify-between items-center py-1">
                <span className="text-gray-300">{tr("Picture in Picture")}</span>
                <kbd className="px-2 py-0.5 rounded bg-white/10 text-amber-300 font-mono text-[11px]">P</kbd>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

