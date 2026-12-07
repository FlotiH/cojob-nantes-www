import { Controller } from "@hotwired/stimulus"

export default class extends Controller {
  static values = { key: { type: String, default: "banner-dismissed" } }

  connect() {
    this.element.classList.remove("hidden")
  }

  dismiss() {
    this.element.remove()
  }
}