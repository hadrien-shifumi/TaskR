/** Select value of the "cross-workspace" option: an absent project cannot
 *  ride a Radix select, so the option carries a sentinel that the change
 *  handler maps back to an empty string. */
export const NO_PROJECT = '__none__';
