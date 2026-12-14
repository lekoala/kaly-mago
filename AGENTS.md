# Agent guidance

- Kaly Mago must extend Mago's guarantees, not duplicate its knowledge of PHP.
- Architectural enforcement must prefer native Mago metadata, semantic resolution and reference graphs over local parsing or receiver-resolution logic.
- When native metadata cannot express a contract precisely, narrow the contract or report the limitation explicitly; do not reconstruct PHP semantics in the extension.
- Read `skills/kaly-mago/SKILL.md` before changing analyzer or architectural contracts.
