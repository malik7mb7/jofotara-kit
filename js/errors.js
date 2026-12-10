/** Thrown when an input cannot be turned into a safe invoice or request. */
export class JofotaraError extends Error {
  /**
   * @param {string} field Which input is wrong, for example "lines[0].quantity".
   * @param {string} message
   */
  constructor(field, message) {
    super(`${field}: ${message}`);
    this.name = "JofotaraError";
    this.field = field;
  }
}
