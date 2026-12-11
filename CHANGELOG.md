# Changelog

All notable changes to jofotara-kit are listed here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-11

First version. It has not been run against the real JoFotara service.

### Added

- Invoice XML for income, general sales and special sales invoices, and their returns, in JavaScript, PHP and Python, following the ISTD technical guide version 1.5.
- A client that sends an invoice and reports it as accepted, rejected, unauthorized or unknown.
- A fake JoFotara server for development and tests. The `jofotara-fake` command has `--help` and `--version`, and a port that is in use or not a number ends with a one-line message (exit code 1 or 2) instead of a stack trace.
- An experimental WooCommerce plugin for new income and general sales invoices. Its screens are in English only.
- `npm test` runs the Python tests with `python3` where it exists and `python` otherwise.
- CI on Ubuntu, Windows and macOS for JavaScript and Python, and on Ubuntu and Windows for PHP.
