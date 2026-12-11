export function extractApiError(error, fallback = 'Request failed. Please try again.') {
  const data = error?.response?.data;
  if (data?.errors && typeof data.errors === 'object') {
    const first = Object.values(data.errors).flat()[0];
    if (first) return String(first);
  }
  return data?.message || error?.message || fallback;
}

export function createResourceState(initialData = null) {
  return {
    data: initialData,
    loading: false,
    error: '',
    lastFetchedAt: null,
  };
}

export function attachAsyncCases(builder, thunk, key) {
  builder
    .addCase(thunk.pending, (state) => {
      state[key].loading = true;
      state[key].error = '';
    })
    .addCase(thunk.fulfilled, (state, action) => {
      state[key].loading = false;
      state[key].data = action.payload;
      state[key].lastFetchedAt = Date.now();
    })
    .addCase(thunk.rejected, (state, action) => {
      state[key].loading = false;
      state[key].error = action.payload || action.error?.message || 'Request failed.';
    });
}
