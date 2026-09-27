import React from 'react';
import { Skeleton, ListSkeleton } from '../ui/skeleton';

export default function DashboardSkeleton() {
  return (
    <div className="space-y-2.5">
      <Skeleton className="h-16 w-full rounded-lg" />
      <Skeleton className="h-20 w-full rounded-lg" />
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-2.5">
        <div className="bg-white rounded-lg border border-gray-200 p-3">
          <ListSkeleton rows={5} />
        </div>
        <div className="bg-white rounded-lg border border-gray-200 p-3">
          <ListSkeleton rows={5} />
        </div>
      </div>
    </div>
  );
}
